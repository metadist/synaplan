<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;

/**
 * The steps that answer in words. They also run after a step whose remote
 * system answered with an error, to say so ({@see DagExecutor}). An answer
 * that had nothing but such failures to work with has explained them: it is
 * not the work the run was asked for ({@see ResultAssembler}).
 */
final class AnswerSteps
{
    public const CAPABILITIES = [
        Capability::Chat,
        Capability::Summarize,
        Capability::Translate,
        Capability::RagQuery,
        Capability::ComposeReply,
    ];

    private function __construct()
    {
    }

    public static function has(TaskNode $node): bool
    {
        return \in_array($node->capability, self::CAPABILITIES, true);
    }

    /**
     * True for an answer step that finished although every step it depends
     * on failed or was skipped, directly or through other answer steps that
     * only explained a failure themselves. An answer step without
     * dependencies did its own work, and so did one that got a result from
     * at least one step.
     *
     * @param array<string, string> $statuses node id => status value
     */
    public static function onlyExplainsFailure(TaskPlan $plan, TaskNode $node, array $statuses): bool
    {
        $settled = [];

        return self::explains($plan, $node, $statuses, $settled);
    }

    /**
     * @param array<string, string>    $statuses
     * @param array<string, bool|null> $settled  the answer for each step looked at, so a step several others depend on
     *                                           is judged once; null while a step is being judged, which only a plan
     *                                           with a cycle reaches: a plan is acyclic, and a broken one must not loop
     */
    private static function explains(TaskPlan $plan, TaskNode $node, array $statuses, array &$settled): bool
    {
        if (\array_key_exists($node->id, $settled)) {
            return $settled[$node->id] ?? false;
        }
        if (!self::has($node) || [] === $node->dependsOn || NodeStatus::Done !== NodeStatus::tryFrom($statuses[$node->id] ?? '')) {
            return $settled[$node->id] = false;
        }
        $settled[$node->id] = null;
        foreach ($node->dependsOn as $id) {
            $status = NodeStatus::tryFrom($statuses[$id] ?? '');
            if (NodeStatus::Failed === $status || NodeStatus::Skipped === $status) {
                continue;
            }
            $dependency = $plan->nodeById($id);
            if (null === $dependency || !self::explains($plan, $dependency, $statuses, $settled)) {
                return $settled[$node->id] = false;
            }
        }

        return $settled[$node->id] = true;
    }
}
