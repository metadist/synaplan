<?php

declare(strict_types=1);

namespace App\Service\Tool\Policy;

use App\Entity\User;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Skill\SkillCatalog;
use App\Service\Tool\SideEffect;
use App\Service\Tool\Source\SkillToolSource;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;

/**
 * The Skills page: which skills an account has, and what its owner decided
 * for the ones that send or save outside the chat.
 */
final readonly class SkillSettings
{
    public const CHOICE_ASK = 'ask';
    public const CHOICE_ALWAYS = 'always';
    public const CHOICE_OFF = 'off';

    public const LOCKED_BY_ENVIRONMENT = 'environment';
    public const LOCKED_BY_ADMINISTRATOR = 'administrator';

    /** Plumbing of a plan and steps only an authored task uses: not a skill a person would look for. */
    private const NOT_LISTED = [
        Capability::ExtractText,
        Capability::Chat,
        Capability::ComposeReply,
        Capability::ToolCall,
        Capability::OutboundWebhook,
        Capability::Condition,
        Capability::AskUser,
    ];

    public function __construct(
        private SkillCatalog $skillCatalog,
        private SkillChoices $skillChoices,
        private ApprovalPolicy $approvalPolicy,
        private ToolsConfig $toolsConfig,
    ) {
    }

    /**
     * @return array{approvalsEnabled: bool, skills: list<array{skill: string, choice: string|null, choices: list<string>, lockedBy: string|null}>}
     */
    public function overview(User $user): array
    {
        $userId = (int) $user->getId();
        $own = $this->skillChoices->all($userId);
        $skills = [];
        foreach ($this->skillCatalog->availableFor($userId) as $descriptor) {
            if (in_array($descriptor->capability, self::NOT_LISTED, true)) {
                continue;
            }
            $capability = $descriptor->capability->value;
            $skills[] = SkillChoices::isSwitchable($capability)
                ? $this->switchable($capability, $userId, $own[$capability] ?? null)
                : ['skill' => $capability, 'choice' => null, 'choices' => [], 'lockedBy' => null];
        }

        return [
            'approvalsEnabled' => $this->toolsConfig->isApprovalsEnabled($userId),
            'skills' => $skills,
        ];
    }

    /**
     * @throws \InvalidArgumentException when the skill has no such choice for this account
     */
    public function choose(User $user, string $capability, string $choice): void
    {
        $userId = (int) $user->getId();
        if (!SkillChoices::isSwitchable($capability)) {
            throw new \InvalidArgumentException('This skill has no setting.');
        }
        $row = $this->switchable($capability, $userId, $this->skillChoices->outcomeFor($userId, $capability));
        if (!in_array($choice, $row['choices'], true)) {
            throw new \InvalidArgumentException('This choice is not available for the skill.');
        }
        $this->skillChoices->set($userId, $capability, match ($choice) {
            self::CHOICE_ALWAYS => PolicyOutcome::Auto,
            self::CHOICE_OFF => PolicyOutcome::Block,
            default => PolicyOutcome::Approve,
        });
        if (self::CHOICE_ALWAYS !== $choice) {
            $this->forgetAlwaysAllowed($userId, $capability);
        }
    }

    /**
     * "Always allow" on an approval of a skill: the skill stops asking, in
     * chats and in tasks. Nothing is kept when the choice is not the person's
     * to make (a pinned instance, an administrator's block or "ask").
     */
    public function alwaysAllow(User $user, string $toolName): void
    {
        $capability = SkillChoices::capabilityOfName($toolName);
        if (null === $capability) {
            return;
        }
        try {
            $this->choose($user, $capability, self::CHOICE_ALWAYS);
        } catch (\InvalidArgumentException) {
            // Approved once. The skill keeps asking.
        }
    }

    /**
     * @return array{skill: string, choice: string, choices: list<string>, lockedBy: string|null}
     */
    private function switchable(string $capability, int $userId, ?PolicyOutcome $own): array
    {
        $tool = new ToolDescriptor(
            SkillToolSource::nameFor(Capability::from($capability)),
            $capability,
            '',
            [],
            SideEffect::Write,
            ToolSource::Skill,
            0,
        );
        $ceiling = $this->approvalPolicy->skillCeiling($tool, $userId);
        if (PolicyOutcome::Block === $ceiling) {
            return ['skill' => $capability, 'choice' => self::CHOICE_OFF, 'choices' => [], 'lockedBy' => self::LOCKED_BY_ADMINISTRATOR];
        }

        $asks = $this->toolsConfig->isApprovalsEnabled($userId);
        $mayRunUnasked = PolicyOutcome::Approve !== $ceiling || !$asks;
        $outcome = $own ?? $this->toolsConfig->defaultOutcome(SideEffect::Write, $userId);
        $choice = match (true) {
            PolicyOutcome::Block === $outcome => self::CHOICE_OFF,
            $asks && (PolicyOutcome::Approve === $outcome || !$mayRunUnasked) => self::CHOICE_ASK,
            default => self::CHOICE_ALWAYS,
        };
        $choices = array_values(array_filter([
            $asks ? self::CHOICE_ASK : null,
            $mayRunUnasked ? self::CHOICE_ALWAYS : null,
            self::CHOICE_OFF,
        ]));
        $pinned = $this->skillChoices->isPinned();

        return [
            'skill' => $capability,
            'choice' => $choice,
            'choices' => $pinned ? [] : $choices,
            'lockedBy' => $pinned ? self::LOCKED_BY_ENVIRONMENT : null,
        ];
    }

    private function forgetAlwaysAllowed(int $userId, string $capability): void
    {
        $tool = SkillToolSource::nameFor(Capability::from($capability));
        foreach ($this->toolsConfig->alwaysAllowed($userId) as $scope => $tools) {
            if (in_array($tool, $tools, true)) {
                $this->toolsConfig->removeAlwaysAllow($userId, $scope, $tool);
            }
        }
    }
}
