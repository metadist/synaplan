<?php

declare(strict_types=1);

namespace App\Service\Multitask;

use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskPlan;

/**
 * Whether a plan in which no step succeeded is answered again by the legacy
 * chat router, or keeps the failure its own steps reported.
 */
final class PlanFallbackRule
{
    /**
     * Capabilities the legacy chat router cannot perform. Falling back to it
     * after such a plan failed produces an answer that denies the capability
     * ("I can't execute code", "there is no Backblaze connection") and hides
     * the real error (U8). Surface the node's own failure instead.
     */
    private const NO_CHAT_FALLBACK = [
        Capability::CodeRun,
        Capability::McpFetch,
        Capability::McpAction,
        Capability::FolderFetch,
        Capability::Research,
    ];

    /**
     * A step that failed with a sentence of its own
     * ({@see NodeResult::explainedFailure()}) has already said what went
     * wrong, after trying what it could. Running the request again through
     * the router would hide that sentence and start the same work over.
     *
     * A Saved Task run keeps the failure of its steps whatever they were.
     * For a person in a chat the router's answer is a second try they read.
     * Nobody reads along with a task: the router's answer would be stored,
     * and mailed, as the result of a run in which no step did its work, and
     * the task would never be paused.
     *
     * @param array<string, mixed> $assembled the assembled result of the run
     * @param array<string, mixed> $options   the options of the turn
     */
    public static function keepsOwnFailure(TaskPlan $plan, array $assembled, array $options = []): bool
    {
        if (true === ($options['saved_task'] ?? false)) {
            return true;
        }

        $metadata = $assembled['metadata'] ?? null;
        if (\is_array($metadata) && true === ($metadata[NodeResult::META_EXPLAINED] ?? false)) {
            return true;
        }

        foreach ($plan->nodes as $node) {
            if (\in_array($node->capability, self::NO_CHAT_FALLBACK, true)) {
                return true;
            }
        }

        return false;
    }
}
