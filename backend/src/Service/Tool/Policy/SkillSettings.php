<?php

declare(strict_types=1);

namespace App\Service\Tool\Policy;

use App\Entity\User;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Skill\SkillCatalog;
use App\Service\Tool\SideEffect;
use App\Service\Tool\Source\SkillToolSource;
use App\Service\Tool\ToolsConfig;
use Psr\Log\LoggerInterface;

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

    /** On an approval: "Always allow" becomes the person's choice for the skill, in chats and in tasks. */
    public const ALWAYS_ALLOW_SCOPE = 'skill';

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
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{approvalsEnabled: bool, skills: list<array{skill: string, choice: string|null, choices: list<string>, lockedBy: string|null, alwaysInChats: bool}>}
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
                : ['skill' => $capability, 'choice' => null, 'choices' => [], 'lockedBy' => null, 'alwaysInChats' => false];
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
     * to make (a pinned instance, an administrator's block or "ask"), and it
     * never switches a skill back on that is off. The approval is decided by
     * then, so a save that fails is logged and never stops its run.
     *
     * @return bool whether the skill is set to "always allow" now
     */
    public function alwaysAllow(User $user, string $toolName): bool
    {
        $capability = SkillChoices::capabilityOfName($toolName);
        if (null === $capability) {
            return false;
        }
        $userId = (int) $user->getId();
        try {
            if (self::CHOICE_ASK !== $this->switchable($capability, $userId, $this->skillChoices->outcomeFor($userId, $capability))['choice']) {
                return false;
            }
            $this->choose($user, $capability, self::CHOICE_ALWAYS);

            return true;
        } catch (\InvalidArgumentException) {
            // Approved once. The skill keeps asking.
            return false;
        } catch (\Throwable $e) {
            $this->logger->error('Always allow for a skill was not saved', [
                'user' => $userId,
                'skill' => $capability,
                'exception' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * An approval row of a skill its owner decides on. "Always allow" on it
     * becomes their choice for the skill, so the row says so, and it offers
     * "Always allow" only while that click would change something: the skill
     * asks, and the choice is theirs to make.
     *
     * @param array<string, mixed> $row an approval row with `tool` and `canAlwaysAllow`
     *
     * @return array<string, mixed>
     */
    public function decorate(array $row, User $viewer): array
    {
        $capability = is_string($row['tool'] ?? null) ? SkillChoices::capabilityOfName($row['tool']) : null;
        if (null === $capability) {
            return $row;
        }
        $row['alwaysAllowScope'] = self::ALWAYS_ALLOW_SCOPE;
        if (true === ($row['canAlwaysAllow'] ?? false)) {
            $userId = (int) $viewer->getId();
            $state = $this->switchable($capability, $userId, $this->skillChoices->outcomeFor($userId, $capability));
            $row['canAlwaysAllow'] = self::CHOICE_ASK === $state['choice'] && in_array(self::CHOICE_ALWAYS, $state['choices'], true);
        }

        return $row;
    }

    /**
     * Whether an "Always allow" kept for this tool before the Skills page
     * existed still counts. It does not for a skill the environment decides:
     * the entry stays stored and counts again when the pin is lifted.
     */
    public function earlierAlwaysAllowCounts(string $toolName): bool
    {
        return null === SkillChoices::capabilityOfName($toolName) || !$this->skillChoices->isPinned();
    }

    /**
     * @return array{skill: string, choice: string, choices: list<string>, lockedBy: string|null, alwaysInChats: bool}
     */
    private function switchable(string $capability, int $userId, ?PolicyOutcome $own): array
    {
        $tool = SkillChoices::toolFor($capability);
        $ceiling = $this->approvalPolicy->skillCeiling($tool, $userId);
        if (PolicyOutcome::Block === $ceiling) {
            return ['skill' => $capability, 'choice' => self::CHOICE_OFF, 'choices' => [], 'lockedBy' => self::LOCKED_BY_ADMINISTRATOR, 'alwaysInChats' => false];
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
            // The choice says "ask", yet an "Always allow" given on an approval
            // before this page existed still runs the skill in chats. The page
            // says so, and picking "ask" or "off" takes it back.
            'alwaysInChats' => self::CHOICE_ASK === $choice && $this->approvalPolicy->alwaysAllowedInChats($tool, $userId),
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
