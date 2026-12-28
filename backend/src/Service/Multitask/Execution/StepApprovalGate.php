<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Entity\Message;
use App\Entity\User;
use App\Model\AccountLanguage;
use App\Repository\UserRepository;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Tool\Exception\ToolNotRegisteredException;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\ToolExecutionGate;

/**
 * Applies {@see ToolExecutionGate} to a DAG step. Email/folder/calendar
 * runners share this so a write-class skill cannot skip the same policy a
 * `tool_call` step already honours (issue #1883).
 */
final readonly class StepApprovalGate
{
    public function __construct(
        private ToolExecutionGate $executionGate,
        private UserRepository $users,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     * @param string|null          $askRefusal set when the connection behind this step asks first
     *                                         (its own tool permission is approve). A saved task then
     *                                         waits for approval even with `allow_unattended`; a chat
     *                                         reply cannot ask yet, so the step fails with this text
     */
    public function consult(NodeContext $context, TaskNode $node, string $toolName, array $arguments, ?string $askRefusal = null, bool $deliversToOwner = false): ?NodeResult
    {
        $override = is_string($node->params['approval'] ?? null) ? $node->params['approval'] : null;
        $userId = (int) ($context->userId ?? Message::personOf($context->message));
        $actor = $userId > 0 ? $this->users->find($userId) : null;
        // Without an account there is no account language: the run's own one.
        $locale = $actor instanceof User
            ? $actor->getLocale()
            : AccountLanguage::normalize($context->classification['language'] ?? null) ?? 'en';
        // A skill that is off stays off, whether its owner or an administrator
        // switched it off: in a chat, in a task, for a mail to themselves and
        // for a step approved before the switch. The step says so itself, so
        // the reply carries the sentence and no second answer replaces it.
        if ($actor instanceof User) {
            $switchedOff = $this->executionGate->switchedOffRefusal($userId, $toolName, $locale);
            if (null !== $switchedOff) {
                return NodeResult::explainedFailure($switchedOff);
            }
        }
        if ($context->isApproved($node->id)) {
            return null;
        }
        $connectionAsks = null !== $askRefusal;
        // Mailing the account their own result is not an outside write: the
        // default write policy must not pause it. An explicit "block" on the
        // step still wins, and an explicit "ask before" still asks.
        if ($deliversToOwner) {
            if (PolicyOutcome::Block === PolicyOutcome::tryFrom((string) $override)) {
                return NodeResult::failed($this->executionGate->refusal('node_block', $locale));
            }
            if (!$connectionAsks && PolicyOutcome::Approve !== PolicyOutcome::tryFrom((string) $override)) {
                return null;
            }
        }
        if ($connectionAsks && PolicyOutcome::Block !== PolicyOutcome::tryFrom((string) $override)) {
            $override = PolicyOutcome::Approve->value;
        }

        if (!$actor instanceof User) {
            return NodeResult::failed($this->executionGate->refusal('no_account', $locale));
        }

        $runId = is_numeric($context->options['saved_task_run_id'] ?? null) ? (int) $context->options['saved_task_run_id'] : 0;
        $unattended = $runId > 0 || true === ($context->options['saved_task'] ?? false);
        // Interactive chat DAGs record `chat:<message>` approvals, but
        // ResumeApprovalCommandHandler only re-runs a DAG for `task_run:*`.
        // Honor a node-level block; do not pause (and drop) a write until
        // that resume path exists (issue #1883).
        if (!$unattended) {
            if (PolicyOutcome::Block === PolicyOutcome::tryFrom((string) $override)) {
                return NodeResult::failed($this->executionGate->refusal('node_block', $locale));
            }

            return $connectionAsks ? NodeResult::failed($askRefusal) : null;
        }
        $requestedBy = sprintf('task_run:%d:%s', $runId, $node->id);

        try {
            $decision = $this->executionGate->inspect(
                $userId,
                $toolName,
                $arguments,
                $actor,
                PolicyContext::Unattended,
                $requestedBy,
                null,
                !$connectionAsks && true === ($context->options['allow_unattended'] ?? false),
                null,
                $override,
            );
        } catch (ToolNotRegisteredException $e) {
            return NodeResult::failed($e->getMessage());
        }
        if (PolicyOutcome::Block === $decision['outcome']) {
            return NodeResult::failed((string) $decision['refusal']);
        }
        if (PolicyOutcome::Approve === $decision['outcome'] && null !== $decision['approval']) {
            $approval = $decision['approval'];

            return NodeResult::waitingApproval((int) $approval->getId(), $arguments, [
                'tool' => $approval->getTool(),
                'preview' => $approval->getPreview(),
                'expires_at' => $approval->getExpiresAt(),
                'side_effect' => $approval->getSideEffect(),
            ]);
        }

        return null;
    }
}
