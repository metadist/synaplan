<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\Chat;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Repository\ChatRepository;
use App\Repository\WidgetSessionRepository;

/**
 * Deletes single visitor chats of a widget that stays: the chats with their
 * messages, the files uploaded in them, and the sessions.
 */
final readonly class VisitorChatDeletion
{
    public function __construct(
        private WidgetSessionRepository $sessions,
        private ChatRepository $chats,
        private WidgetSessionErasure $erasure,
    ) {
    }

    /**
     * @param array<string> $sessionIds
     *
     * @return int how many sessions were deleted
     */
    public function delete(Widget $widget, array $sessionIds): int
    {
        $sessions = $this->sessions->findBySessionIds($widget->getWidgetId(), $sessionIds);
        $chatIds = array_map(static fn (WidgetSession $session): int => (int) $session->getChatId(), $sessions);
        $inUse = $this->sessions->chatsOfOtherSessions(
            array_values(array_filter($chatIds)),
            array_values(array_map(static fn (WidgetSession $session): int => (int) $session->getId(), $sessions)),
        );

        foreach ($sessions as $session) {
            $this->erasure->erase($session, $this->ownChat($session, $widget->getOwnerId(), $inUse), $widget->getOwnerId());
        }
        $this->sessions->removeAll($sessions);

        return \count($sessions);
    }

    /**
     * Earlier releases took the chat id from the browser, so an old session
     * can name an ordinary chat of the owner or the chat of another visitor.
     *
     * @param list<int> $inUse
     */
    private function ownChat(WidgetSession $session, int $ownerId, array $inUse): ?Chat
    {
        $chatId = $session->getChatId();
        if (null === $chatId || \in_array((int) $chatId, $inUse, true)) {
            return null;
        }
        $chat = $this->chats->find($chatId);

        return $chat instanceof Chat && WidgetSessionErasure::CHAT_SOURCE === $chat->getSource() && $chat->getUserId() === $ownerId ? $chat : null;
    }
}
