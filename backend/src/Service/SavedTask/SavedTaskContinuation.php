<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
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
        private SavedTaskAgentPin $agentPin,
    ) {
    }

    /**
     * The context of the steps after a pause. They run with the agent the
     * steps before it ran with: same instructions, knowledge, model and tool
     * settings, and usage rows that carry the agent. What the run writes
     * itself stays in the owner's account language.
     *
     * @throws SavedTaskAgentUnavailableException when the task's agent is paused or can no longer be used
     */
    public function context(SavedTaskRun $run, SavedTask $task, User $owner): NodeContext
    {
        $pin = $this->agentPin->forContinuation($task, $run, $this->rehydrator->messageOf($run));

        return $this->rehydrator->fromRun($run, $pin['options'] + SavedTaskContinuationOptions::of($run, $task, $owner), $pin['classification']);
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
