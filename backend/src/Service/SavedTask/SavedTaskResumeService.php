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
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\NodeStatus;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\RateLimitService;
use App\Service\SavedTask\Graph\SavedTaskPlanFactory;
use App\Service\Tool\ApprovalReference;
use App\Service\Tool\Exception\ToolNotRegisteredException;
use Psr\Log\LoggerInterface;

/**
 * Continues a paused run with a step its owner approved. Of several steps that
 * wait, each runs once, in the order they are approved.
 */
final readonly class SavedTaskResumeService
{
    public function __construct(
        private SavedTaskRunRepository $runs,
        private SavedTaskRepository $tasks,
        private UserRepository $users,
        private ApprovalRepository $approvals,
        private SavedTaskPlanFactory $planFactory,
        private SavedTaskContinuation $steps,
        private RateLimitService $rateLimits,
        private LoggerInterface $logger,
        private ApprovedStepCheck $check,
        private SavedTaskResumeReply $reply,
        private SavedTaskPausedRun $pausedRun,
        private SavedTaskRunOutcome $outcome,
        private SavedTaskStepCards $cards,
    ) {
    }

    /**
     * @throws SavedTaskRunBusyException    while another worker takes the run further
     * @throws SavedTaskNotWaitingException when the run does not wait for this step and this approval
     * @throws SavedTaskNotFoundException
     * @throws SavedTaskDisabledException
     * @throws ToolNotRegisteredException   after the run ended for that reason
     */
    public function resume(int $runId, string $nodeId, int $approvalId): SavedTaskRun
    {
        return $this->pausedRun->take($runId, fn (): SavedTaskRun => $this->continue($runId, $nodeId, $approvalId));
    }

    private function continue(int $runId, string $nodeId, int $approvalId): SavedTaskRun
    {
        $run = $this->runs->find($runId);
        if (!$run instanceof SavedTaskRun) {
            throw new SavedTaskNotFoundException();
        }
        if (SavedTaskRun::STATUS_WAITING_APPROVAL !== $run->getStatus()) {
            throw new SavedTaskNotWaitingException();
        }
        $task = $this->tasks->find($run->getSavedTaskId());
        if (!$task instanceof SavedTask) {
            throw new SavedTaskNotFoundException();
        }
        $user = $this->users->find($task->getOwnerId());
        if (!$user instanceof User) {
            throw new SavedTaskDisabledException(SavedTaskDisabledException::NO_ACCOUNT);
        }
        $approval = $this->approvedFor($run, $task, $runId, $nodeId, $approvalId);
        $lost = $this->pausedRun->lostStep($run);
        if (null !== $lost) {
            // This step or another one may have run: neither it nor a further one starts now.
            return $this->fail($run, $task, null, $lost, $this->reply->refusal($user, 'result_not_saved'));
        }

        $limit = $this->rateLimits->checkLimit($user, 'MESSAGES');
        if (empty($limit['allowed'])) {
            return $this->fail($run, $task, $approval, $nodeId, $this->reply->refusal($user, 'usage_limit'));
        }
        if (!$this->check->knowsTool($approval)) {
            $this->fail($run, $task, $approval, $nodeId, $this->reply->missingTool($user, $approval->getTool()));

            throw new ToolNotRegisteredException($approval->getTool());
        }

        try {
            $plan = $this->planFactory->forRun($task, $run->getPlanSnapshot());
            $context = $this->steps->context($run, $task, $user);
            $earlier = $context->getResult($nodeId);
            if (null !== $earlier && !$earlier->isWaitingApproval()) {
                // An earlier try stopped before the run was recorded. The step may have run, so it never runs again.
                return $this->fail($run, $task, $approval, $nodeId, NodeStatus::Skipped === $earlier->status && null !== $earlier->error ? $earlier->error : $this->reply->refusal($user, 'result_not_saved'));
            }
            $refusal = $this->check->refusal($plan->nodeById($nodeId), $context, $approval, $user);
            if (null !== $refusal) {
                return $this->fail($run, $task, $approval, $nodeId, $refusal);
            }
            $context->grantApproval($nodeId, $approvalId);
            $before = $context->allResults();
            $assembled = $this->steps->run($run, $plan, $context, $nodeId, $this->check->approvedArgs($approval));
        } catch (SavedTaskRunBusyException $e) {
            throw $e;
        } catch (SavedTaskAgentUnavailableException $e) {
            return $this->fail($run, $task, $approval, $nodeId, $this->reply->refusal($user, $e->reasonKey));
        } catch (\Throwable $e) {
            // A second try could run the approved step twice.
            $this->logger->error('Saved task did not continue after an approval', [
                'run_id' => $runId,
                'node_id' => $nodeId,
                'approval_id' => $approvalId,
                'exception' => $e,
            ]);

            return $this->fail($run, $task, $approval, $nodeId, $this->reply->failedStep($user, null));
        }

        // The step the owner approved decides: whatever another step delivered
        // or still waits for, an approved action that failed is not done.
        if ('failed' === ($assembled['node_statuses'][$nodeId] ?? '') || !empty($assembled['all_failed'])) {
            return $this->fail($run, $task, $approval, $nodeId, $this->reply->failedStep($user, $context->getResult($nodeId)?->error));
        }

        // Stored together with the run: the step ran, whatever comes after it.
        $approval->markExecuted('task_run:'.$runId);
        $this->approvals->save($approval, false);
        $this->settle($run, $task, $user, $assembled);
        // Last, when everything is saved: a chat that cannot be written must
        // not leave the run waiting. A run that paused again has not ended.
        if (SavedTaskRun::STATUS_WAITING_APPROVAL !== $run->getStatus()) {
            $this->reply->post($task, $run, $assembled, self::reports($plan, $before));
            // Its text is in the chat now, so its card folds it.
            $this->cards->show($run);
        }
        $this->logger->info('Saved task resumed after approval', [
            'run_id' => $runId,
            'node_id' => $nodeId,
            'approval_id' => $approval->getId(),
        ]);

        return $run;
    }

    /**
     * The approval this run paused for: same owner, decided, and requested by
     * exactly this run and step. Anything else is not a match.
     *
     * @throws SavedTaskNotFoundException
     * @throws SavedTaskNotWaitingException
     */
    private function approvedFor(SavedTaskRun $run, SavedTask $task, int $runId, string $nodeId, int $approvalId): Approval
    {
        $approval = $this->approvals->find($approvalId);
        if (!$approval instanceof Approval) {
            throw new SavedTaskNotFoundException();
        }
        if ($approval->getOwnerId() !== $task->getOwnerId()
            || Approval::STATUS_APPROVED !== $approval->getStatus()
            || $approval->getRequestedBy() !== ApprovalReference::taskRun($runId, $nodeId)->raw
            || !$this->pausedRun->waitsFor($run, $nodeId)) {
            throw new SavedTaskNotWaitingException();
        }

        return $approval;
    }

    /**
     * @param array<string, mixed>&array{node_statuses: array<string, string>} $assembled
     */
    private function settle(SavedTaskRun $run, SavedTask $task, User $user, array $assembled): void
    {
        $waiting = array_search('waiting_approval', $assembled['node_statuses'], true);
        if (false !== $waiting) {
            $this->outcome->waitsAgain($run, (string) $waiting);

            return;
        }
        $mailError = $this->reply->mail($task, $user, $assembled);
        if (null !== $mailError) {
            $this->outcome->failed($run, $task, $mailError);
        } else {
            $this->outcome->completed($run, $task);
        }
    }

    /**
     * Ends the run without its approved step, and says so in the chat.
     *
     * @param Approval|null $approval null leaves every open request to the end of the run
     */
    private function fail(SavedTaskRun $run, SavedTask $task, ?Approval $approval, string $nodeId, string $sentence): SavedTaskRun
    {
        if (null !== $approval) {
            $approval->markFailed($sentence);
            $this->approvals->save($approval, false);
        }
        $this->outcome->failed($run, $task, $sentence, $nodeId);
        $this->reply->postFailedStep($task, $run, $sentence);

        return $run;
    }

    /**
     * @param array<string, NodeResult> $results
     *
     * @return list<string>
     */
    private static function reports(TaskPlan $plan, array $results): array
    {
        $reports = [];
        foreach ($plan->nodes as $node) {
            if (Capability::Research === $node->capability) {
                $reports[] = $results[$node->id]->text ?? '';
            }
        }

        return $reports;
    }
}
