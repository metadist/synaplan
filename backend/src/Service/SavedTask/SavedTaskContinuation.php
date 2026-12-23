<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\TaskPlanStore;

/** Runs the step a run paused for and the steps after it, with what the steps before the pause delivered. */
final readonly class SavedTaskContinuation
{
    public function __construct(
        private NodeContextRehydrator $rehydrator,
        private DagExecutor $dagExecutor,
        private TaskPlanStore $plans,
    ) {
    }

    public function context(SavedTaskRun $run, SavedTask $task): NodeContext
    {
        return $this->rehydrator->fromRun($run, SavedTaskContinuationOptions::of($run, $task));
    }

    /**
     * @param array<string, mixed> $args what the step was waiting for
     *
     * @return array<string, mixed>&array{node_statuses: array<string, string>, all_failed: bool} the assembled result
     *
     * @throws SavedTaskRunBusyException when another worker started the step
     */
    public function run(SavedTaskRun $run, TaskPlan $plan, NodeContext $context, string $nodeId, array $args): array
    {
        $messageId = $run->getMessageId();
        if (null !== $messageId && true === $context->getResult($nodeId)?->isWaitingApproval() && !$this->plans->claimWaiting($messageId, $nodeId)) {
            throw new SavedTaskRunBusyException((int) $run->getId());
        }
        $before = $context->allResults();
        $assembled = $this->dagExecutor->resume($plan, $context, $nodeId, $args);
        if (null !== $messageId) {
            $this->plans->storeResumed($messageId, $plan, $context, $before);
        }

        return $assembled;
    }
}
