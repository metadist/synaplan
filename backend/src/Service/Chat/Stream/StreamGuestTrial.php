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
 * dropped connection never reached the count. The check and the count are
 * one database statement, so turns sent at the same time cannot take more
 * messages than are left. The client gets the new balance at once, so the
 * banner is right even when the answer never ends.
 */
final readonly class StreamGuestTrial
{
    public function __construct(
        private GuestSessionService $guests,
    ) {
    }

    /**
     * @return bool false when no trial message was left; the client got `guest_limit_reached`
     */
    public function spend(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state): bool
    {
        $session = $turn->caller->guestSession;
        if (null === $session) {
            return true;
        }

        $chatId = is_numeric($state->chatId) ? (int) $state->chatId : null;
        if (!$this->guests->spendMessage($session, $chatId)) {
            $sse->send('guest_limit_reached', ['message' => 'Guest message limit reached', 'action' => 'signup_required']);

            return false;
        }

        $sse->send('guest_remaining', [
            'remaining' => $this->guests->getRemainingMessages($session),
            'maxMessages' => $session->getMaxMessages(),
            'limitReached' => $this->guests->isLimitReached($session),
        ]);

        return true;
    }
}
