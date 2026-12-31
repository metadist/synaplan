<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Repository\ChatRepository;
use App\Repository\VisitorUploadRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Chat\ChatDeletionService;
use Psr\Log\LoggerInterface;

/**
 * Deletes single visitor chats of a widget that stays: the chats with their
 * messages, the files uploaded in them, and the sessions. The owner does it
 * in the widget's inbox or in the list of all their chats.
 */
final readonly class VisitorChatDeletion
{
    public function __construct(
        private WidgetSessionRepository $sessions,
        private ChatRepository $chats,
        private WidgetSessionErasure $erasure,
        private ChatDeletionService $chatDeletion,
        private VisitorUploadRepository $uploads,
        private VisitorUploadDeletion $uploadDeletion,
        private LoggerInterface $logger,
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
     * Deletes the chat its owner picked, whoever wrote in it. Every session
     * that names it goes too, with its uploads, or the inbox would list
     * visitors nobody can read any more. A chat no widget of the owner uses is
     * deleted like any other.
     */
    public function deleteChat(int $ownerId, Chat $chat): void
    {
        // Read before the chat goes, because its deletion empties the sessions.
        // What the visitor uploads from then on belongs to their next chat.
        $sessionIds = $uploadIds = [];
        foreach ($this->sessions->ofChat((int) $chat->getId(), $ownerId) as $session) {
            $sessionIds[] = (int) $session->getId();
            foreach ($this->uploads->ofSession((int) $session->getId()) as $upload) {
                $uploadIds[] = (int) $upload->getId();
            }
        }
        if (!$this->chatDeletion->deleteOwnedChat($ownerId, $chat)) {
            return;
        }

        // The rows first: should this be interrupted, the hourly run deletes
        // the uploads whose session is gone ({@see DeletedWidgetCleanup}).
        $this->sessions->deleteWithoutChat($sessionIds, $uploadIds);
        foreach ($uploadIds as $uploadId) {
            $this->deleteUpload($uploadId, $ownerId);
        }
    }

    private function deleteUpload(int $uploadId, int $ownerId): void
    {
        try {
            $upload = $this->uploads->find($uploadId);
            if ($upload instanceof File) {
                $this->uploadDeletion->delete($upload, $ownerId);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Upload of a deleted visitor chat could not be deleted', ['file_id' => $uploadId, 'exception' => $e]);
        }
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
