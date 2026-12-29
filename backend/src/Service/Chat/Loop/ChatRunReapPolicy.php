<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Approval;
use App\Repository\ApprovalRepository;
use App\Repository\ChatRepository;
use App\Service\Run\RunReapPolicy;
use App\Service\Run\RunState;

/**
 * What the run reaper may not decide alone for a chat run. A run that waits
 * for an approval takes the decision once the row has one (an expired row
 * counts as declined), or ends as stopped when its owner stopped it. A run
 * whose unit was lost twice ends as interrupted. Every run it ends still
 * reaches its chat.
 */
final readonly class ChatRunReapPolicy implements RunReapPolicy
{
    /** A wait with no decision is declined before the checkpoint's own lifetime runs out. */
    public const MAX_WAIT_SECONDS = (ChatRunStore::ACTIVE_TTL_HOURS - 2) * 3600;

    /** A run that waits for an answer is saved again this often, long before its checkpoint expires. */
    public const KEEP_ALIVE_SECONDS = 24 * 3600;

    private const FIRST_UNIT = 1;

    public function __construct(
        private ChatRunStore $store,
        private ApprovalRepository $approvals,
        private ChatRunApprovals $runApprovals,
        private ChatRunResume $resume,
        private ChatRunStep $step,
        private ChatRunUnitHandler $handler,
        private ChatRunMediaWake $media,
        private ChatRepository $chats,
    ) {
    }

    public function isWaiting(RunState $state): bool
    {
        return ChatRunStatus::Waiting === ChatRunUnitHandler::chat($state)->status;
    }

    public function reapWait(RunState $state, int $ageSeconds): bool
    {
        $state = ChatRunUnitHandler::chat($state);
        if ($this->store->runs()->cancelRequested($state->runId)) {
            return $this->stop($state);
        }
        if (ChatRunState::WAIT_QUESTION === $state->waitReason) {
            return $this->keepAsking($state, $ageSeconds);
        }
        if (ChatRunState::WAIT_MEDIA === $state->waitReason) {
            // Media jobs end by their own deadline, so this wait ends too.
            return $this->media->check($state);
        }
        $approvalId = $state->awaitedApproval();
        if (null === $approvalId) {
            return false;
        }
        $approval = $this->approvals->find($approvalId);
        $decision = $approval instanceof Approval ? $this->runApprovals->decision($approval) : ChatRunState::DECISION_REJECTED;
        if (null === $decision && $ageSeconds >= self::MAX_WAIT_SECONDS) {
            $decision = ChatRunState::DECISION_REJECTED;
            $this->runApprovals->expire($approvalId);
        }

        return null !== $decision && $this->resume->continue($state, $approvalId, $decision);
    }

    /**
     * A question has no deadline: the run waits until its person answers or
     * stops it. Saving the checkpoint again keeps it from expiring. Nobody can
     * answer in a chat that is gone, so its run is left to expire. An
     * incognito run has no chat.
     */
    private function keepAsking(ChatRunState $state, int $ageSeconds): bool
    {
        if ($ageSeconds >= self::KEEP_ALIVE_SECONDS && (0 === $state->chatId || $this->chats->count(['id' => $state->chatId]) > 0)) {
            $this->store->runs()->underClaim($state, ChatRunUnitHandler::LEASE_MS, static fn (): bool => true);
        }

        return false;
    }

    public function resumeUnit(RunState $state): string
    {
        return ChatRunStep::UNIT;
    }

    public function interrupt(RunState $fresh, int $attempt): bool
    {
        $fresh = ChatRunUnitHandler::chat($fresh);
        if (!$fresh->isTerminal()) {
            $this->step->interrupt($fresh);
        }

        return true;
    }

    /**
     * Ends a run nobody works on the moment its person stops it, not at the
     * next reap: one that waits, so a film still being made stops at once,
     * and one whose first unit has not begun. That unit may never have been
     * queued, and until the reaper came the chat would take no message.
     * A run whose unit holds its claim right now is left to that unit and
     * to the reaper.
     */
    public function stopIdle(ChatRunState $state): bool
    {
        return (ChatRunStatus::Waiting === $state->status || self::FIRST_UNIT === $state->expectedSeq())
            && !$state->isTerminal()
            && $this->store->runs()->cancelRequested($state->runId)
            && $this->stop($state);
    }

    public function closed(RunState $state): void
    {
        $this->handler->settle(ChatRunUnitHandler::chat($state));
    }

    public function ended(RunState $state): bool
    {
        return $this->handler->settle(ChatRunUnitHandler::chat($state));
    }

    private function stop(ChatRunState $state): bool
    {
        $saved = $this->store->runs()->underClaim($state, ChatRunUnitHandler::LEASE_MS, function ($fresh): bool {
            $this->step->stop(ChatRunUnitHandler::chat($fresh));

            return true;
        });
        if (null === $saved) {
            return false;
        }
        $this->closed($saved);

        return true;
    }
}
