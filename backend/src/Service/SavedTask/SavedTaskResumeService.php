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
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\TaskPlanStore;
use App\Service\RateLimitService;
use App\Service\SavedTask\Graph\SavedTaskPlanFactory;
use App\Service\SavedTask\Graph\StepInputResolver;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\ApprovalReference;
use App\Service\Tool\Exception\ToolNotRegisteredException;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\Source\SkillToolSource;
use App\Service\Tool\ToolRegistry;
use Psr\Log\LoggerInterface;

final readonly class SavedTaskResumeService
{
    private ApprovalArgsRedactor $redactor;

    public function __construct(
        private SavedTaskRunRepository $runs,
        private SavedTaskRepository $tasks,
        private UserRepository $users,
        private ApprovalRepository $approvals,
        private SavedTaskPlanFactory $planFactory,
        private NodeContextRehydrator $rehydrator,
        private DagExecutor $dagExecutor,
        private TaskPlanStore $planStore,
        private RateLimitService $rateLimits,
        private ToolRegistry $registry,
        private LoggerInterface $logger,
        private ApprovalPolicy $approvalPolicy,
        private StepInputResolver $inputs,
        private SavedTaskResumeReply $reply,
    ) {
        // A stateless helper, built here so the frozen constructor size does not grow.
        $this->redactor = new ApprovalArgsRedactor();
    }

    public function resume(int $runId, string $nodeId, int $approvalId): SavedTaskRun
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
            throw new SavedTaskDisabledException('This account cannot run Saved Tasks');
        }
        $approval = $this->approvals->find($approvalId);
        if (!$approval instanceof Approval) {
            throw new SavedTaskNotFoundException();
        }
        // The approval must be the one this run paused for: same owner, decided,
        // and requested by exactly this run and step. Anything else is not a match.
        if ($approval->getOwnerId() !== $task->getOwnerId()
            || Approval::STATUS_APPROVED !== $approval->getStatus()
            || $approval->getRequestedBy() !== ApprovalReference::taskRun($runId, $nodeId)->raw
            || $run->getWaitingNode() !== $nodeId) {
            throw new SavedTaskNotWaitingException();
        }

        $limit = $this->rateLimits->checkLimit($user, 'MESSAGES');
        if (empty($limit['allowed'])) {
            $run->markFailed('Your usage limit was reached, so this run was skipped.');
            $run->clearWaitingNode();
            $this->runs->save($run);

            return $run;
        }

        $descriptor = $this->registry->get($task->getOwnerId(), $approval->getTool());
        if (null === $descriptor) {
            return $this->failResume($run, $task, $approval, (new ToolNotRegisteredException($approval->getTool()))->getMessage(), true);
        }

        $plan = $this->planFactory->forRun($task, $run->getPlanSnapshot());
        $node = $plan->nodeById($nodeId);
        $context = $this->rehydrator->fromRun($run, SavedTaskContinuationOptions::of($run, $task));

        if (null !== $node && Capability::ToolCall === $node->capability) {
            $bound = $this->recheckToolCall($node, $context, $approval, $task, $user);
            if (null !== $bound) {
                return $this->failResume($run, $task, $approval, $bound);
            }
        } elseif (null !== $node && str_starts_with($approval->getTool(), 'skill:')) {
            if (SkillToolSource::nameFor($node->capability) !== $approval->getTool()) {
                return $this->failResume($run, $task, $approval, $this->reply->refusal($user, 'approval_mismatch'));
            }
        }

        $context->grantApproval($nodeId, $approvalId);
        $before = $context->allResults();
        $assembled = $this->dagExecutor->resume($plan, $context, $nodeId, $approval->getArgs() ?? []);

        if (null !== $run->getMessageId()) {
            $this->planStore->storeResumed($run->getMessageId(), $plan, $context, $before);
        }

        $this->settle($run, $task, $user, $approval, $assembled, $runId, $nodeId, $context->getResult($nodeId)?->error);
        // Last, when everything is saved: a chat that cannot be written must
        // not leave the run waiting. A run that paused again has not ended.
        if (Approval::STATUS_FAILED === $approval->getStatus()) {
            $this->reply->postFailedStep($task, $run, (string) $run->getError());
        } elseif (SavedTaskRun::STATUS_WAITING_APPROVAL !== $run->getStatus()) {
            $this->reply->post($task, $run, $assembled, self::reports($plan, $before));
        }

        return $run;
    }

    /**
     * @param array{content: string, node_statuses: array<string, string>, all_failed: bool} $assembled
     */
    private function settle(
        SavedTaskRun $run,
        SavedTask $task,
        User $user,
        Approval $approval,
        array $assembled,
        int $runId,
        string $nodeId,
        ?string $reason,
    ): void {
        $statuses = $assembled['node_statuses'];
        // The step the owner approved decides: whatever another step delivered
        // or still waits for, an approved action that failed is not done.
        if ('failed' === ($statuses[$nodeId] ?? '') || !empty($assembled['all_failed'])) {
            $this->failResume($run, $task, $approval, $this->reply->failedStep($user, $reason));

            return;
        }

        $waiting = $this->waitingNode($statuses);
        if (null !== $waiting) {
            $run->markWaitingApproval($waiting, $run->getMessageId(), $run->getPlanSnapshot());
            $this->runs->save($run);

            return;
        }

        $mailError = $this->reply->mail($task, $user, $assembled);
        if (null !== $mailError) {
            $run->markFailed($mailError, $run->getMessageId(), $run->getPlanSnapshot());
            $task->recordFailure();
        } else {
            $run->markCompleted($run->getMessageId(), $run->getPlanSnapshot());
            $task->recordSuccess();
        }
        $run->clearWaitingNode();
        $this->runs->save($run);
        $this->tasks->save($task);
        $approval->markExecuted('task_run:'.$runId);
        $this->approvals->save($approval);

        $this->logger->info('Saved task resumed after approval', [
            'run_id' => $runId,
            'node_id' => $nodeId,
            'approval_id' => $approval->getId(),
        ]);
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

    /**
     * Re-check the bound tool and arguments, and re-run policy without loosening.
     */
    private function recheckToolCall(TaskNode $node, NodeContext $context, Approval $approval, SavedTask $task, User $user): ?string
    {
        $toolName = is_string($node->params['tool'] ?? null) ? trim($node->params['tool']) : '';
        if ($toolName !== $approval->getTool()) {
            return $this->reply->refusal($user, 'approval_mismatch');
        }
        $rawInputs = is_array($node->params['inputs'] ?? null) ? $node->params['inputs'] : $node->inputs;
        $args = $this->inputs->resolveAll($rawInputs, $context);
        // Stored approval arguments are redacted; compare like with like.
        if ($this->argsDiffer($this->redactor->redact($args), \App\Service\Tool\ApprovalService::executionArgs($approval))) {
            return $this->reply->refusal($user, 'approval_mismatch');
        }
        $descriptor = $this->registry->get($task->getOwnerId(), $toolName);
        if (null === $descriptor) {
            return (new ToolNotRegisteredException($toolName))->getMessage();
        }
        $override = PolicyOutcome::tryFrom((string) ($node->params['approval'] ?? ''));
        $outcome = $this->approvalPolicy->decide(
            $descriptor,
            $task->getOwnerId(),
            PolicyContext::Unattended,
            null,
            false,
            null,
            $override,
        );
        if (PolicyOutcome::Block === $outcome) {
            return $this->reply->refusal($user, PolicyOutcome::Block === $override ? 'node_block' : 'admin_off');
        }

        return null;
    }

    /**
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private function argsDiffer(array $left, array $right): bool
    {
        return json_encode($this->normalizeArgs($left)) !== json_encode($this->normalizeArgs($right));
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function normalizeArgs(array $args): array
    {
        foreach ($args as $key => $value) {
            if (is_array($value)) {
                $args[$key] = $this->normalizeArgs($this->stringKeyed($value));
            }
        }
        ksort($args);

        return $args;
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<string, mixed>
     */
    private function stringKeyed(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    private function failResume(
        SavedTaskRun $run,
        SavedTask $task,
        Approval $approval,
        string $error,
        bool $throwNotRegistered = false,
    ): SavedTaskRun {
        $run->markFailed($error, $run->getMessageId(), $run->getPlanSnapshot());
        $run->clearWaitingNode();
        $task->recordFailure();
        $this->runs->save($run);
        $this->tasks->save($task);
        $approval->markFailed($error);
        $this->approvals->save($approval);
        if ($throwNotRegistered) {
            throw new ToolNotRegisteredException($approval->getTool());
        }

        return $run;
    }

    /**
     * @param array<string, string> $statuses
     */
    private function waitingNode(array $statuses): ?string
    {
        foreach ($statuses as $nodeId => $status) {
            if ('waiting_approval' === $status) {
                return $nodeId;
            }
        }

        return null;
    }
}
