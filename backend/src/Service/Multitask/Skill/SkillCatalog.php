<?php

declare(strict_types=1);

namespace App\Service\Multitask\Skill;

use App\Entity\Message;
use App\Service\Agent\Policy\AssistantSkillGate;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Runtime\RuntimeProfile;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\Policy\SkillChoices;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Collects every runner's {@see SkillDescriptor} and renders the planner
 * prompt's `[CAPABILITYLIST]` from them (release-4.0 catalog-lite).
 *
 * Rendering is deterministic: capabilities appear in {@see Capability::values()}
 * order (the enum declaration order), independent of runner registration
 * order — this is what keeps the rendered planner prompt stable and lets the
 * PlannerPromptCharacterizationTest prove byte-equivalence across refactors.
 *
 * A capability without a descriptor renders with an empty description (the
 * exact behaviour of the previous hard-coded array's `?? ''` fallback) so a
 * missing declaration degrades visibly in the prompt instead of crashing the
 * planner.
 */
final class SkillCatalog
{
    /** @var array<string, SkillDescriptor> capability value => descriptor */
    private array $byCapability = [];

    /**
     * @param iterable<TaskRunner>        $runners
     * @param MultitaskRoutingConfig|null $routingConfig resolves per-block enable
     *                                                   flags; null (unit tests)
     *                                                   falls back to each
     *                                                   descriptor's enabledDefault
     */
    public function __construct(
        #[AutowireIterator('app.multitask.runner')]
        iterable $runners = [],
        private readonly ?MultitaskRoutingConfig $routingConfig = null,
        private readonly ?SkillChoices $skillChoices = null,
    ) {
        foreach ($runners as $runner) {
            foreach ($runner->describe() as $descriptor) {
                $this->byCapability[$descriptor->capability->value] = $descriptor;
            }
        }
    }

    public function descriptorFor(Capability $capability): ?SkillDescriptor
    {
        return $this->byCapability[$capability->value] ?? null;
    }

    /**
     * Every registered skill, including flag-gated ones. The tool registry
     * lists them; planner rendering still omits disabled capabilities.
     *
     * @return list<SkillDescriptor>
     */
    public function descriptors(): array
    {
        return array_values($this->byCapability);
    }

    /**
     * The skills this account can use: registered, switched on for the
     * account, and with their engine installed. In enum declaration order.
     *
     * @return list<SkillDescriptor>
     */
    public function availableFor(?int $userId): array
    {
        $available = [];
        foreach (Capability::cases() as $capability) {
            $descriptor = $this->byCapability[$capability->value] ?? null;
            if (null !== $descriptor && $this->isEnabled($descriptor, $userId) && $descriptor->isAvailable()) {
                $available[] = $descriptor;
            }
        }

        return $available;
    }

    /**
     * Render the `[CAPABILITYLIST]` block: one `- "capability": summary` line
     * per capability, plus any per-user dynamic note a descriptor contributes.
     *
     * @param array<string, mixed> $context per-turn render context for dynamic
     *                                      blocks: `topic` (resolved routing
     *                                      topic), `topic_metadata` (its
     *                                      BPROMPTMETA key/value map),
     *                                      `message_text` and `message` (the
     *                                      turn's message and its entity),
     *                                      `hiddenCapabilities` (capability
     *                                      values this turn must not plan)
     */
    public function renderCapabilityList(?int $userId = null, array $context = []): string
    {
        $lines = [];
        $allowed = $context['allowedCapabilities'] ?? null;
        $hidden = is_array($context['hiddenCapabilities'] ?? null) ? $context['hiddenCapabilities'] : [];
        // A skill switched off for the account is not planned, and the planner
        // is told so: the reply can then say why. The runner refuses it as well.
        $switchedOff = [];
        foreach ($this->skillChoices?->all((int) $userId) ?? [] as $switchable => $choice) {
            if (PolicyOutcome::Block === $choice) {
                $switchedOff[] = $switchable;
            }
        }
        $off = [];
        foreach (Capability::cases() as $capability) {
            if (is_array($allowed) && !in_array($capability->value, $allowed, true)) {
                continue;
            }
            if (in_array($capability->value, $hidden, true)) {
                continue;
            }
            $profile = $context['runtime_profile'] ?? $context['assistant'] ?? null;
            if ($profile instanceof RuntimeProfile && !AssistantSkillGate::allows($profile, $capability->value)) {
                continue;
            }
            $descriptor = $this->byCapability[$capability->value] ?? null;

            // Flag-gated blocks (url_fetch, mcp_fetch, email_search …) are
            // omitted entirely when disabled: the planner never learns they
            // exist, so it cannot emit them (plan 09 §6 — plan-time gate; the
            // runner re-checks the flag at run time as defense in depth).
            if (null !== $descriptor && !$this->isEnabled($descriptor, $userId)) {
                continue;
            }

            // Engine-gated blocks (document_export needs the office converter)
            // are omitted the same way when the install lacks the engine.
            if (null !== $descriptor && !$descriptor->isAvailable()) {
                continue;
            }

            // Named only here, after every other reason to leave it out: a
            // skill this turn may not plan anyway gets no note.
            if (in_array($capability->value, $switchedOff, true)) {
                $off[] = $capability->value;
                continue;
            }

            $note = null !== $descriptor && null !== $descriptor->dynamicNote
                ? ($descriptor->dynamicNote)($userId, $context)
                : null;
            $hasNote = is_string($note) && '' !== trim($note);

            // A dynamic block with nothing to offer this user/turn (no
            // connected servers, topic not entitled) stays invisible.
            if (null !== $descriptor && $descriptor->requiresDynamicNote && !$hasNote) {
                continue;
            }

            $lines[] = '- "'.$capability->value.'": '.(null !== $descriptor ? $descriptor->summary : '');
            if ($hasNote) {
                $lines[] = rtrim($note);
            }
        }
        if ([] !== $off) {
            $lines[] = '';
            $lines[] = SwitchedOffSkillsNote::render($off);
        }

        return implode("\n", $lines);
    }

    /**
     * Let a skill repair a decoded plan before validation. A no-op when no
     * skill registered an adjuster. Used so a title change named only by
     * page title still searches before it writes, and so a calendar step
     * keeps only a start the person named.
     *
     * @param array<string, mixed>                                     $payload
     * @param list<string>|null                                        $allowedCapabilities
     * @param Message|null                                             $message             the message being planned; an adjuster that
     *                                                                                      needs more than its text (its attachments) reads it here
     * @param array<int, Message|array{role: string, content: string}> $thread              the conversation before it, oldest first
     *
     * @return array<string, mixed>
     */
    public function adjustPlan(
        array $payload,
        string $messageText,
        ?int $userId,
        ?array $allowedCapabilities = null,
        string $topic = '',
        ?Message $message = null,
        array $thread = [],
    ): array {
        foreach ($this->byCapability as $descriptor) {
            if (null === $descriptor->planAdjuster) {
                continue;
            }
            $payload = ($descriptor->planAdjuster)($payload, $messageText, $userId, $allowedCapabilities, $topic, $message, $thread);
        }

        return $payload;
    }

    private function isEnabled(SkillDescriptor $descriptor, ?int $userId): bool
    {
        if (null === $descriptor->enabledFlag) {
            return true;
        }
        if (null === $this->routingConfig) {
            return $descriptor->enabledDefault;
        }

        return $this->routingConfig->isFeatureEnabled($descriptor->enabledFlag, $userId, $descriptor->enabledDefault);
    }
}
