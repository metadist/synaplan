<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Service\Chat\GuestSessionService;
use App\Service\Realtime\SseWriter;

/**
 * Spends one of a guest's trial messages when the turn starts.
 *
 * Counting only a completed answer let a guest skip the trial limit: a turn
 * that ends in Stop, a provider error, a model that cannot stream, or a
 * dropped connection never reached the count. The client gets the new
 * balance at once, so the banner is right even when the answer never ends.
 */
final readonly class StreamGuestTrial
{
    public function __construct(
        private GuestSessionService $guests,
    ) {
    }

    public function spend(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state): void
    {
        $session = $turn->caller->guestSession;
        if (null === $session) {
            return;
        }

        if (is_numeric($state->chatId)) {
            $this->guests->attachChat($session, (int) $state->chatId);
        }
        $this->guests->incrementCount($session);
        $sse->send('guest_remaining', [
            'remaining' => $this->guests->getRemainingMessages($session),
            'maxMessages' => $session->getMaxMessages(),
            'limitReached' => $this->guests->isLimitReached($session),
        ]);
    }
}
