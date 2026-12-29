<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\SavedTaskRun;
use App\Message\ResumeSavedTaskRunCommand;
use App\Repository\ApprovalRepository;
use App\Repository\SavedTaskRunRepository;
use App\Service\Multitask\Execution\NodeStatus;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Tool\ApprovalReference;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Lets one worker at a time take a paused run further. Several steps of a run
 * can wait, and their approvals are answered in any order, also while another
 * one is being worked on: that answer is taken up as soon as the run is free.
 */
final readonly class SavedTaskPausedRun
{
    private const LOCK_SECONDS = SavedTaskTickService::ABANDONED_RUN_SECONDS;

    public function __construct(
        private LockFactory $locks,
        private SavedTaskRunRepository $runs,
        private TaskPlanStore $plans,
        private ApprovalRepository $approvals,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * Throws a {@see SavedTaskRunBusyException} while another worker has the run.
     *
     * @template T
     *
     * @param \Closure(): T $work settles a waiting step or ends the run, or throws
     *
     * @return T
     */
    public function take(int $runId, \Closure $work): mixed
    {
        $lock = $this->locks->createLock('saved-task-run-'.$runId, self::LOCK_SECONDS);
        if (!$lock->acquire()) {
            throw new SavedTaskRunBusyException($runId);
        }
        try {
            // The caller may have read the run before the last worker was done with it.
            $this->runs->reload($runId);
            $result = $work();
        } finally {
            $lock->release();
        }
        $this->takeUpAnswer($runId);

        return $result;
    }

    /**
     * Continues a run that still waits for a step whose approval is answered
     * already, also when a worker started that step and stopped half way.
     */
    public function takeUpAnswer(int $runId): void
    {
        $run = $this->runs->find($runId);
        if (!$run instanceof SavedTaskRun) {
            return;
        }
        foreach ($this->approvals->findAnsweredOfRun($runId) as $approval) {
            $nodeId = ApprovalReference::parse($approval->getRequestedBy())->nodeId;
            if (null !== $nodeId && $this->waitsFor($run, $nodeId)) {
                // One at a time: the worker that handles it looks for the next.
                $this->bus->dispatch(new ResumeSavedTaskRunCommand($runId, $nodeId, (int) $approval->getId()));

                return;
            }
        }
    }

    /**
     * A step that was started and never finished: its worker stopped half way.
     * Only for the worker that has the run, any other sees steps at work. A
     * Saved Task has no background jobs ({@see SavedTaskContinuationOptions}).
     */
    public function lostStep(SavedTaskRun $run): ?string
    {
        $steps = null === $run->getMessageId() ? [] : $this->plans->unfinishedSteps($run->getMessageId());
        $lost = array_search(NodeStatus::Running, $steps, true);

        return false === $lost ? null : (string) $lost;
    }

    public function waitsFor(SavedTaskRun $run, string $nodeId): bool
    {
        return SavedTaskRun::STATUS_WAITING_APPROVAL === $run->getStatus()
            && ($run->getWaitingNode() === $nodeId || (null !== $run->getMessageId() && in_array(
                $this->plans->unfinishedSteps($run->getMessageId())[$nodeId] ?? null,
                [NodeStatus::WaitingApproval, NodeStatus::Running],
                true,
            )));
    }
}
