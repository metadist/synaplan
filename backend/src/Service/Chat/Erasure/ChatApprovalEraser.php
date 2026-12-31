<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\DeletedChatApprovals;
use App\Service\Chat\Loop\ChatRunApprovals;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The approvals the chat asked for, whoever decided on them. The row stays,
 * because it says who allowed what and when. The preview and the arguments
 * go: they repeat what was said in the chat. An open approval is closed.
 *
 * Runs while the messages are still there, because an approval names one. A
 * run at work can ask for one more until its checkpoint is gone, so the
 * approvals of the runs are taken once more after that
 * ({@see ChatRunEraser} queues it before this).
 */
#[AsTaggedItem(priority: 75)]
final readonly class ChatApprovalEraser implements ChatDataEraserInterface
{
    public function __construct(
        private DeletedChatApprovals $approvals,
        private ClockInterface $clock,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $this->forget($this->approvals->askedByMessagesOf($erasure->chatIds));
        $ofRuns = array_map(ChatRunApprovals::requestedBy(...), $erasure->runIds);
        if ([] === $ofRuns) {
            return;
        }
        $this->forget($this->approvals->askedBy($ofRuns));
        $erasure->afterCommit(fn () => $this->forget($this->approvals->askedBy($ofRuns)));
    }

    /**
     * @param list<int> $ids
     */
    private function forget(array $ids): void
    {
        $this->approvals->forget($ids, $this->clock->now()->getTimestamp());
    }

    public static function covers(): array
    {
        return ['BAPPROVALS'];
    }
}
