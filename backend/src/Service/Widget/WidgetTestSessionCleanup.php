<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\Chat;
use App\Entity\WidgetSession;
use App\Repository\ChatRepository;
use App\Repository\VisitorUploadRepository;
use App\Repository\WidgetRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Chat\ChatDeletionService;
use App\Service\File\FileGroupDeletionService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes what a widget test left behind: its chat with the messages, and
 * the files uploaded in it.
 *
 * Closing a test keeps the emptied session row. An answer or an upload that
 * is still on its way writes to that row, so the hourly clean-up finds it.
 * Every step can be repeated after an interruption.
 */
final readonly class WidgetTestSessionCleanup
{
    private const CHAT_SOURCE = 'widget';

    public function __construct(
        private WidgetSessionRepository $sessions,
        private WidgetRepository $widgets,
        private ChatRepository $chats,
        private ChatDeletionService $chatDeletion,
        private VisitorUploadRepository $uploads,
        private FileGroupDeletionService $files,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Ends a test under the id the browser knows, which has no `test_`
     * prefix. A visitor's session is never found this way.
     *
     * @return bool false when nothing was stored for that test
     */
    public function end(string $widgetId, string $sessionId): bool
    {
        $session = $this->sessions->findByWidgetAndSession($widgetId, WidgetSessionId::forTest($sessionId));
        if (null === $session || !$session->isTest()) {
            return false;
        }
        $this->clear($session);

        return true;
    }

    public function remove(WidgetSession $session): void
    {
        $this->clear($session);
        $this->sessions->remove($session, true);
    }

    private function clear(WidgetSession $session): void
    {
        if (!$session->isTest()) {
            throw new \LogicException('Only a test session is cleared.');
        }

        $widgetOwnerId = $this->widgets->findByWidgetId($session->getWidgetId())?->getOwnerId();
        $chat = $this->ownChat($session, $widgetOwnerId);
        // Uploads of earlier releases sit in the owner's search index. Once
        // the widget is deleted, the test's chat still names the account.
        $ownerId = $widgetOwnerId ?? $chat?->getUserId() ?? 0;

        if (null !== $chat) {
            $this->deleteChat($chat);
        }
        $this->deleteUploads($session, $ownerId);

        $session->forgetTest();
        $this->em->flush();
    }

    /**
     * Earlier releases took the chat id from the browser, so an old test
     * session can name a chat that is not its own: only a widget chat of the
     * widget's owner that no visitor's session uses is the test's.
     */
    private function ownChat(WidgetSession $session, ?int $widgetOwnerId): ?Chat
    {
        $chatId = $session->getChatId();
        $chat = null !== $chatId ? $this->chats->find($chatId) : null;
        if (!$chat instanceof Chat || self::CHAT_SOURCE !== $chat->getSource()) {
            return null;
        }
        if (null !== $widgetOwnerId && $chat->getUserId() !== $widgetOwnerId) {
            return null;
        }

        return $this->sessions->isVisitorChat((int) $chatId) ? null : $chat;
    }

    private function deleteChat(Chat $chat): void
    {
        $this->em->wrapInTransaction(function () use ($chat): void {
            // An answer stored meanwhile waits for this lock and then finds
            // no chat; without it, its row would outlive the chat.
            $this->em->lock($chat, LockMode::PESSIMISTIC_WRITE);
            $this->chatDeletion->deleteOwnedChat($chat->getUserId(), $chat);
        });
    }

    private function deleteUploads(WidgetSession $session, int $ownerId): void
    {
        foreach ($this->uploads->ofSession((int) $session->getId()) as $upload) {
            $this->files->deleteFile($ownerId, $upload);
        }
    }
}
