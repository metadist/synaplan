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
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Ends the Saved Task run that waited for an approval it did not get: the
 * owner rejected it, or nobody answered in time. Such a run counts as a
 * failure of the task. An approval of anything else than a run is left alone.
 */
final readonly class UnapprovedTaskRun
{
    public function __construct(
        private SavedTaskRunRepository $runs,
        private SavedTaskRepository $tasks,
        private UserRepository $users,
        private TranslatorInterface $translator,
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
        $run = $this->runs->find($reference->runId);
        if (!$run instanceof SavedTaskRun || SavedTaskRun::STATUS_WAITING_APPROVAL !== $run->getStatus()) {
            return;
        }
        if (!$this->runs->failIfWaiting($reference->runId)) {
            return;
        }
        $owner = $this->users->find($approval->getOwnerId());
        $locale = $owner instanceof User ? $owner->getLocale() : 'en';
        $error = $this->translator->trans('approval.task_run.'.$reason, [], 'approvals', $locale);
        // What the steps before the pause did stays readable in the history.
        $run->markFailed($error, $run->getMessageId(), $run->getPlanSnapshot());
        $run->clearWaitingNode();
        $this->runs->save($run);

        $task = $this->tasks->find($run->getSavedTaskId());
        if ($task instanceof SavedTask) {
            $task->recordFailure();
            $this->tasks->save($task);
        }
    }
}
