<?php

declare(strict_types=1);

namespace App\Service\Tool\Policy;

use App\Service\Compute\ComputeConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\SideEffect;
use App\Service\Tool\Source\ChatRunSendToolSource;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;

/**
 * Resolves auto / approve / block. Most restrictive wins (block > approve > auto)
 * across the base outcome, group policy, assistant definition and the step.
 *
 * For an MCP tool the base outcome is the connection's own choice for that
 * tool (McpToolPermissions), which replaces the instance default. Nothing
 * loosens it afterwards: not the owner's "always allow" list, not an
 * `allow_unattended` step. An unattended run only tightens it: a write or
 * destructive tool that resolves to `auto` asks, unless the step allows
 * unattended runs. Every other tool keeps the instance default, and a
 * resolved `approve` may still loosen to `auto` by `allow_unattended` on an
 * unattended write-class step or by the owner's "always allow" list.
 * None of these can unblock.
 *
 * For a skill a person decides on ({@see SkillChoices}) their own choice
 * replaces the instance default, unless that default blocks. "Always allow"
 * runs it without asking in chats and in tasks, "off" refuses it everywhere,
 * and "ask first" is loosened the same way as the instance default. A block
 * by an administrator or a group switches such a skill off in every path as
 * well ({@see skillOffReason}). While the environment pins these choices, a
 * person's earlier "always allow" does not loosen them; an
 * `allow_unattended` step still does.
 */
final readonly class ApprovalPolicy
{
    /** Refusal keys of {@see skillOffReason}, under `approval.refusal.` in the approvals translations. */
    public const REASON_ADMINISTRATOR = 'admin_off';
    public const REASON_OWNER = 'skill_off';

    public function __construct(
        private ToolsConfig $toolsConfig,
        private GroupPolicyProviderInterface $groupPolicy,
        private AssistantPolicyProviderInterface $assistantPolicy,
        private ?ComputeConfig $computeConfig = null,
        private ?SkillChoices $skillChoices = null,
    ) {
    }

    /**
     * @param array<string, mixed>|null $assistantTools
     * @param bool                      $escalateToApproval the call's arguments delete content, so it asks
     *                                                      even when the tool is set to auto
     */
    public function decide(
        ToolDescriptor $tool,
        int $actorId,
        PolicyContext $context,
        ?array $assistantTools = null,
        bool $allowUnattended = false,
        ?string $assistantKey = null,
        ?PolicyOutcome $nodeOverride = null,
        bool $escalateToApproval = false,
    ): PolicyOutcome {
        $class = $tool->sideEffect;
        $restrictions = [
            $this->groupPolicy->outcomeFor($actorId, $tool, $class),
            $this->assistantPolicy->outcomeFor($assistantTools, $tool, $class),
            $nodeOverride,
            $escalateToApproval ? PolicyOutcome::Approve : null,
        ];
        $connection = $this->connectionOutcome($tool);
        $base = $connection ?? $this->baseOutcome($tool, $actorId, $class, $context);
        $resolved = $this->mostRestrictive([$base, ...$restrictions]);
        if (null !== $connection) {
            return $this->unattendedTightened($resolved, $class, $context, $allowUnattended);
        }
        if (PolicyOutcome::Approve !== $resolved || SideEffect::Write !== $class) {
            return $resolved;
        }
        if (PolicyContext::Unattended === $context && $allowUnattended) {
            return PolicyOutcome::Auto;
        }
        if ($this->isAlwaysAllowed($actorId, $assistantKey, $tool)) {
            return PolicyOutcome::Auto;
        }

        return $resolved;
    }

    /**
     * The connection's own choice for this MCP tool, or null when the tool
     * does not come with one (not an MCP tool, or a descriptor built without
     * a connection).
     */
    public function connectionOutcome(ToolDescriptor $tool): ?PolicyOutcome
    {
        if (ToolSource::Mcp !== $tool->source) {
            return null;
        }
        $raw = $tool->meta[McpToolMeta::CONNECTION_OUTCOME] ?? null;

        return is_string($raw) ? PolicyOutcome::tryFrom($raw) : null;
    }

    public function canAlwaysAllow(PolicyOutcome $resolved): bool
    {
        return PolicyOutcome::Approve === $resolved;
    }

    private function baseOutcome(ToolDescriptor $tool, int $actorId, SideEffect $class, PolicyContext $context): PolicyOutcome
    {
        if (ToolDescriptor::POLICY_OWN_ARTEFACT === $tool->policyException && $actorId === $tool->ownerId) {
            return PolicyOutcome::Auto;
        }

        if (Capability::CodeRun->value === $tool->name || ToolSource::Compute === $tool->source) {
            return $this->computeBaseOutcome($context);
        }

        $default = $this->toolsConfig->defaultOutcome($class, $actorId);
        if (PolicyOutcome::Block === $default) {
            return $default;
        }

        return $this->ownSkillChoice($tool, $actorId) ?? $default;
    }

    /**
     * Whether the person switched this skill off themselves. It holds in every
     * path: with approvals off, and for a call approved earlier.
     */
    public function skillSwitchedOff(ToolDescriptor $tool, int $actorId): bool
    {
        return PolicyOutcome::Block === $this->ownSkillChoice($tool, $actorId);
    }

    /**
     * Why a skill a person decides on never runs for this account, as the key
     * of its refusal text, or null when it may run. A block by an
     * administrator or a group, and one the environment pins, is named as
     * theirs: the person cannot undo it on the Skills page. It holds in every
     * path: with approvals off, for a call approved earlier, and for a step
     * that runs without asking. Every other tool answers null.
     *
     * @return self::REASON_*|null
     */
    public function skillOffReason(ToolDescriptor $tool, int $actorId): ?string
    {
        if (null === SkillChoices::capabilityOf($tool)) {
            return null;
        }
        if (PolicyOutcome::Block === $this->skillCeiling($tool, $actorId)) {
            return self::REASON_ADMINISTRATOR;
        }
        if (!$this->skillSwitchedOff($tool, $actorId)) {
            return null;
        }

        return true === $this->skillChoices?->isPinned() ? self::REASON_ADMINISTRATOR : self::REASON_OWNER;
    }

    /**
     * Whether an "Always allow" the person gave on an approval card before
     * the Skills page existed still runs this tool without asking in their
     * chats. It never reached their tasks.
     */
    public function alwaysAllowedInChats(ToolDescriptor $tool, int $actorId): bool
    {
        return $this->isAlwaysAllowed($actorId, ApprovalService::CHAT_RUN_KEY, $tool);
    }

    /**
     * The strictest outcome an administrator or a group sets for this skill,
     * which the person's own choice cannot loosen. Auto when nothing holds it.
     */
    public function skillCeiling(ToolDescriptor $tool, int $actorId): PolicyOutcome
    {
        $default = $this->toolsConfig->defaultOutcome($tool->sideEffect, $actorId);

        return $this->mostRestrictive([
            PolicyOutcome::Block === $default ? $default : null,
            $this->groupPolicy->outcomeFor($actorId, $tool, $tool->sideEffect),
        ]);
    }

    private function ownSkillChoice(ToolDescriptor $tool, int $actorId): ?PolicyOutcome
    {
        $capability = SkillChoices::capabilityOf($tool);
        if (null === $capability || null === $this->skillChoices) {
            return null;
        }

        return $this->skillChoices->outcomeFor($actorId, $capability);
    }

    private function computeBaseOutcome(PolicyContext $context): PolicyOutcome
    {
        $raw = PolicyContext::Unattended === $context
            ? ($this->computeConfig?->policyUnattended() ?? ComputeConfig::POLICY_APPROVE)
            : ($this->computeConfig?->policyInteractive() ?? ComputeConfig::POLICY_AUTO);

        return PolicyOutcome::tryFrom($raw) ?? PolicyOutcome::Approve;
    }

    private function unattendedTightened(PolicyOutcome $resolved, SideEffect $class, PolicyContext $context, bool $allowUnattended): PolicyOutcome
    {
        if (PolicyContext::Unattended === $context && PolicyOutcome::Auto === $resolved
            && SideEffect::Read !== $class && !$allowUnattended) {
            return PolicyOutcome::Approve;
        }

        return $resolved;
    }

    private function isAlwaysAllowed(int $actorId, ?string $assistantKey, ToolDescriptor $tool): bool
    {
        if (null === $assistantKey || '' === $assistantKey || ChatRunSendToolSource::asksEveryTime($tool->name) || $this->environmentDecides($tool)) {
            return false;
        }
        $allowed = $this->toolsConfig->alwaysAllowTools($actorId, $assistantKey);

        return in_array($tool->name, $allowed, true) || in_array($tool->callName(), $allowed, true);
    }

    /**
     * `CONFIG_TOOLS_SKILL_POLICY` decides the skills a person would otherwise
     * decide on, for every account. That includes a skill the map leaves out,
     * which then follows the instance default with nothing personal on top.
     */
    private function environmentDecides(ToolDescriptor $tool): bool
    {
        return null !== SkillChoices::capabilityOf($tool) && true === $this->skillChoices?->isPinned();
    }

    /**
     * @param list<PolicyOutcome|null> $outcomes
     */
    private function mostRestrictive(array $outcomes): PolicyOutcome
    {
        $best = PolicyOutcome::Auto;
        foreach ($outcomes as $outcome) {
            if (null !== $outcome && $outcome->isMoreRestrictiveThan($best)) {
                $best = $outcome;
            }
        }

        return $best;
    }
}
