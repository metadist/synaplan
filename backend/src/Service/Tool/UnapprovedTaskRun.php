<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\SavedTask\SavedTaskPausedRun;
use App\Service\SavedTask\SavedTaskResumeReply;
use App\Service\SavedTask\SavedTaskRunBusyException;
use App\Service\SavedTask\SavedTaskRunOutcome;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Ends the Saved Task run that waited for an approval it did not get: the
 * owner rejected it, or nobody answered in time. Such a run counts as a
 * failure of the task, and its chat says why it ended. An approval of anything
 * else than a run is left alone.
 */
final readonly class UnapprovedTaskRun
{
    public function __construct(
        private SavedTaskRunRepository $runs,
        private SavedTaskRepository $tasks,
        private UserRepository $users,
        private TranslatorInterface $translator,
        private SavedTaskPausedRun $pausedRun,
        private SavedTaskRunOutcome $outcome,
        private SavedTaskResumeReply $reply,
    ) {
    }

    public function rejected(Approval $approval): void
    {
        $this->end($approval, 'rejected');
    }

    public function expired(Approval $approval): void
    {
        $this->end($approval, 'expired');
    }

    /**
     * @param string $reason key under `approval.task_run` of the `approvals` catalog
     */
    private function end(Approval $approval, string $reason): void
    {
        $reference = ApprovalReference::parse($approval->getRequestedBy());
        if (ApprovalReference::KIND_TASK_RUN !== $reference->kind || null === $reference->runId) {
            return;
        }
        $runId = $reference->runId;
        try {
            $this->pausedRun->take($runId, fn () => $this->endWaiting($runId, $reference->nodeId, $approval, $reason));
        } catch (SavedTaskRunBusyException) {
            // The worker that takes the run further sees this answer when it is done.
        }
    }

    private function endWaiting(int $runId, ?string $nodeId, Approval $approval, string $reason): void
    {
        $run = $this->runs->find($runId);
        if (!$run instanceof SavedTaskRun || SavedTaskRun::STATUS_WAITING_APPROVAL !== $run->getStatus()) {
            return;
        }
        $owner = $this->users->find($approval->getOwnerId());
        $locale = $owner instanceof User ? $owner->getLocale() : 'en';
        $error = $this->translator->trans('approval.task_run.'.$reason, [], 'approvals', $locale);
        $task = $this->tasks->find($run->getSavedTaskId());
        $task = $task instanceof SavedTask ? $task : null;
        $this->outcome->failed($run, $task, $error, $nodeId);
        if (null !== $task) {
            $this->reply->postFailedStep($task, $run, $error);
        }
    }
}
