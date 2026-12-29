<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Approval;
use App\Repository\ApprovalRepository;
use App\Service\Run\RunIds;
use App\Service\Tool\ApprovalArgs;
use App\Service\Tool\ApprovalService;
use Psr\Clock\ClockInterface;

/**
 * The approvals a chat run asked for. A run only runs a write that its owner
 * approved for exactly this run and this tool, with the arguments it asked for.
 */
final readonly class ChatRunApprovals
{
    public const PREFIX = 'chat_run:';

    /** The key under which a person's "Always allow" choices for chat runs are kept. */
    public const ASSISTANT_KEY = ApprovalService::CHAT_RUN_KEY;

    /** What the model is told when the row no longer holds what the person approved. */
    public const ARGS_LOST = 'The person approved this action, but the details they approved can no longer be read in full, so nothing ran and its approval card is closed. Do not try it again in this run. Tell the person that the action did not run, and that they can ask for it again: a new card opens then.';

    /** Kept on the row of an approval that was still open when its run ended. */
    private const RUN_ENDED = 'chat_run_ended';

    public function __construct(
        private ApprovalRepository $approvals,
        private ClockInterface $clock,
        private ApprovalArgs $args,
    ) {
    }

    public static function requestedBy(string $runId): string
    {
        return self::PREFIX.$runId;
    }

    /** The run an approval belongs to, or null when it is not a chat run's. */
    public static function runOf(string $requestedBy): ?string
    {
        if (!str_starts_with($requestedBy, self::PREFIX)) {
            return null;
        }
        $runId = substr($requestedBy, \strlen(self::PREFIX));

        return 1 === preg_match(RunIds::PATTERN, $runId) ? $runId : null;
    }

    /**
     * The arguments to run with, or null when this approval does not allow
     * the call: another owner, another run, another tool, not approved, or its
     * arguments cannot be read any more.
     *
     * @return array<string, mixed>|null
     */
    public function approvedArgs(int $approvalId, ChatRunState $state, string $tool): ?array
    {
        $approval = $this->approved($approvalId, $state, $tool);

        return null === $approval ? null : $this->args->open($approval);
    }

    /**
     * What a call gives back whose approval lets nothing run: it is settled
     * already, its arguments cannot be read any more, or it was not approved.
     */
    public function notRun(int $approvalId, ChatRunState $state, string $tool): ChatToolResult
    {
        $ran = $this->alreadyRan($approvalId, $state);
        if (null !== $ran) {
            return $ran;
        }
        if (null !== $this->approved($approvalId, $state, $tool)) {
            $this->executed($approvalId, false);

            return ChatToolResult::failed(self::ARGS_LOST)->shownAs(ChatRunStepText::DetailsLost->in($state->locale));
        }

        return ChatToolResult::declined(ChatRunStep::DECLINED);
    }

    private function approved(int $approvalId, ChatRunState $state, string $tool): ?Approval
    {
        $approval = $this->approvals->find($approvalId);

        return $approval instanceof Approval
            && $approval->getOwnerId() === $state->userId
            && Approval::STATUS_APPROVED === $approval->getStatus()
            && $approval->getRequestedBy() === self::requestedBy($state->runId)
            && $approval->getTool() === $tool ? $approval : null;
    }

    /**
     * What a call gives back that this run ran already, or null. A unit that
     * was lost after the call comes back to it: the action happened or
     * did not succeed, only its result is gone.
     */
    private function alreadyRan(int $approvalId, ChatRunState $state): ?ChatToolResult
    {
        $approval = $this->approvals->find($approvalId);
        if (!$approval instanceof Approval || $approval->getOwnerId() !== $state->userId || $approval->getRequestedBy() !== self::requestedBy($state->runId)) {
            return null;
        }

        return match ($approval->getStatus()) {
            Approval::STATUS_EXECUTED => ChatToolResult::text(RegistryChatRunToolbox::ALREADY_RAN)->shownAs(ChatRunStepText::ResultLost->in($state->locale)),
            Approval::STATUS_FAILED => ChatToolResult::failed(RegistryChatRunToolbox::ALREADY_FAILED)->shownAs(ChatRunStepText::ReasonLost->in($state->locale)),
            default => null,
        };
    }

    /**
     * The run no longer waits for this approval: take the open card away, so
     * nobody approves an action that will not run.
     */
    public function expire(int $approvalId): void
    {
        $this->approvals->expireIfPending($approvalId, $this->clock->now()->getTimestamp());
    }

    /**
     * The runs ended: close every approval they left. One nobody answered
     * expires; one that was approved failed, because its action will not run
     * any more. An earlier one is left when its call was refused after all,
     * for example because the file to send is gone.
     */
    public function closeOpen(string ...$runIds): void
    {
        foreach ($this->approvals->findOpenForRequestedBy(...array_map(self::requestedBy(...), array_values($runIds))) as $approval) {
            $this->approvals->closeIfOpen($approval, self::RUN_ENDED);
        }
    }

    /** Whether this approval was given and its action has not run. */
    public function isUnused(int $approvalId): bool
    {
        return Approval::STATUS_APPROVED === $this->approvals->find($approvalId)?->getStatus();
    }

    public function executed(int $approvalId, bool $ok): void
    {
        $approval = $this->approvals->find($approvalId);
        if (!$approval instanceof Approval || Approval::STATUS_APPROVED !== $approval->getStatus()) {
            return;
        }
        $ok ? $approval->markExecuted('chat_run') : $approval->markFailed('chat_run_failed');
        $this->approvals->save($approval);
    }

    /** The decision on an approval as the run reads it, or null while it is still open. */
    public function decision(Approval $approval): ?string
    {
        return match ($approval->getStatus()) {
            Approval::STATUS_APPROVED => ChatRunState::DECISION_APPROVED,
            Approval::STATUS_REJECTED, Approval::STATUS_EXPIRED => ChatRunState::DECISION_REJECTED,
            default => null,
        };
    }
}
