<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Approval;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\Multitask\Execution\NodeStatus;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Tool\ApprovalRealtimeNotifier;
use App\Service\Tool\ApprovalReference;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Records how a paused run went on: finished, waiting again, or ended without
 * finishing. The history and the cards in the chat follow. A run that ended
 * leaves nothing that waits, neither in the chat nor among the approvals, and
 * the owner hears when the failure paused the task. What the chat says about
 * it is up to the caller.
 */
final readonly class SavedTaskRunOutcome
{
    public function __construct(
        private SavedTaskRunRepository $runs,
        private SavedTaskRepository $tasks,
        private UserRepository $users,
        private ApprovalRepository $approvals,
        private TaskPlanStore $plans,
        private SavedTaskStepCards $cards,
        private SavedTaskResultMail $mail,
        private ApprovalRealtimeNotifier $realtime,
        private TranslatorInterface $translator,
    ) {
    }

    public function completed(SavedTaskRun $run, SavedTask $task): void
    {
        $run->markCompleted($run->getMessageId(), $this->cards->snapshot($run));
        $run->clearWaitingNode();
        $task->recordSuccess();
        $this->runs->save($run);
        $this->tasks->save($task);
        $this->cards->show($run);
    }

    public function waitsAgain(SavedTaskRun $run, string $nodeId): void
    {
        $run->markWaitingApproval($nodeId, $run->getMessageId(), $this->cards->snapshot($run));
        $this->runs->save($run);
        $this->cards->show($run);
    }

    /**
     * @param string      $error  why the run ended, as the history shows it
     * @param string|null $nodeId the step that did not run or did not finish for that reason
     */
    public function failed(SavedTaskRun $run, ?SavedTask $task, string $error, ?string $nodeId = null): void
    {
        $owner = $task instanceof SavedTask ? $this->users->find($task->getOwnerId()) : null;
        $wasEnabled = true === $task?->isEnabled();
        // All or nothing: a step that is written off while its run still waits would be asked for by nobody.
        $closed = $this->runs->atOnce(function () use ($run, $task, $error, $nodeId, $owner): array {
            $messageId = $run->getMessageId();
            $reasons = [];
            foreach (null === $messageId ? [] : $this->plans->unfinishedSteps($messageId) as $step => $status) {
                $step = (string) $step;
                $reasons[$step] = $step === $nodeId ? $error : $this->reason($status, $owner);
                $this->plans->endUnfinished($messageId, $step, NodeStatus::Running === $status ? NodeStatus::Failed : NodeStatus::Skipped, $reasons[$step]);
            }
            $requests = $this->openRequests($run);
            $run->markFailed($error, $messageId, $this->cards->snapshot($run));
            $run->clearWaitingNode();
            $this->runs->save($run);
            if ($task instanceof SavedTask) {
                $task->recordFailure();
                $this->tasks->save($task);
            }
            $closed = [];
            foreach ($requests as $step => $approval) {
                // An approved request whose step is finished has done its work.
                if (($approval->isPending() || isset($reasons[$step]))
                    && $this->approvals->closeIfOpen($approval, $reasons[$step] ?? $this->reason(NodeStatus::WaitingApproval, $owner))) {
                    $closed[] = $approval;
                }
            }

            return $closed;
        });

        foreach ($closed as $approval) {
            $this->realtime->decided($approval);
        }
        $this->cards->show($run);
        if ($wasEnabled && $owner instanceof User && $task->isAutoPaused()) {
            $this->mail->pauseNotice($task, $owner, $error);
        }
    }

    /** Closes the request of a step whose run has ended. */
    public function close(Approval $approval): void
    {
        if ($this->approvals->closeIfOpen($approval, $this->reason(NodeStatus::WaitingApproval, $this->users->find($approval->getOwnerId())))) {
            $this->realtime->decided($approval);
        }
    }

    /**
     * @return array<array-key, Approval> the requests of the run whose step can still run, by step
     */
    private function openRequests(SavedTaskRun $run): array
    {
        $requests = [];
        foreach ($this->approvals->findOpenOfRun((int) $run->getId()) as $approval) {
            $requests[(string) ApprovalReference::parse($approval->getRequestedBy())->nodeId] = $approval;
        }

        return $requests;
    }

    /** Why a step did not finish; a step that never came up has nothing to explain. */
    private function reason(NodeStatus $status, ?User $owner): ?string
    {
        $key = match ($status) {
            NodeStatus::Running => 'approval.refusal.result_not_saved',
            NodeStatus::Pending => null,
            default => 'approval.task_run.run_ended',
        };

        return null === $key ? null : $this->translator->trans($key, [], 'approvals', $owner?->getLocale() ?? 'en');
    }
}
