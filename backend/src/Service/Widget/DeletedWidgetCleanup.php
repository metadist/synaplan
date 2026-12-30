<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\WidgetSession;
use App\Repository\ChatRepository;
use App\Repository\VisitorUploadRepository;
use App\Repository\WidgetEventRepository;
use App\Repository\WidgetSessionRepository;
use App\Repository\WidgetSummaryRepository;
use App\Service\Infrastructure\EntityManagerRecovery;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Deletes what is left of deleted widgets: the chats with their visitors, the
 * files the visitors uploaded, and the summaries written from those chats.
 *
 * Whatever has no widget any more is found by that alone, so it does not
 * matter how or when the widget was deleted.
 */
final readonly class DeletedWidgetCleanup
{
    public const PAGE_SIZE = 50;

    /**
     * An emptied session row stays this long. By then a message, an answer or
     * an upload that was on its way has arrived, and the next run empties the
     * row once more or deletes it.
     */
    public const ROW_KEPT_SECONDS = 3600;

    /** Only a run that was killed keeps its lock this long. */
    private const LOCK_SECONDS = 300;

    public function __construct(
        private WidgetSessionRepository $sessions,
        private ChatRepository $chats,
        private VisitorUploadRepository $uploads,
        private WidgetSummaryRepository $summaries,
        private WidgetEventRepository $events,
        private WidgetSessionErasure $erasure,
        private VisitorUploadDeletion $uploadDeletion,
        private EntityManagerRecovery $recovery,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * One deleted widget. Does nothing while the widget exists.
     *
     * @param int $until no further session is started after this moment; one always is, so a caller that goes on later gets on
     */
    public function ofWidget(string $widgetId, int $afterSessionId, int $until): DeletedWidgetCleanupResult
    {
        if (0 === $afterSessionId) {
            $this->deleteSummariesAndEvents();
        }

        return $this->sweepSessions($widgetId, $afterSessionId, $until, false);
    }

    /**
     * Every deleted widget, and the uploads whose session is deleted.
     */
    public function ofAll(int $until, bool $dryRun = false): DeletedWidgetCleanupResult
    {
        if (!$dryRun) {
            $this->deleteSummariesAndEvents();
        }
        $result = $this->sweepSessions(null, 0, $until, $dryRun);
        if ($dryRun || null !== $result->continueAfter) {
            return $result;
        }

        return new DeletedWidgetCleanupResult($result->sessions, $result->failed + $this->sweepUploads($until), null);
    }

    private function deleteSummariesAndEvents(): void
    {
        $this->summaries->deleteOfDeletedWidgets();
        $this->events->deleteOfDeletedWidgets();
    }

    private function sweepSessions(?string $widgetId, int $afterId, int $until, bool $dryRun): DeletedWidgetCleanupResult
    {
        $done = 0;
        $failed = 0;
        while ([] !== $page = $this->sessions->ofDeletedWidgetsAfter($afterId, self::PAGE_SIZE, time() - self::ROW_KEPT_SECONDS, $widgetId)) {
            $inUse = $this->sessions->chatsOfExistingWidgets(array_values(array_map(intval(...), array_filter($page))));
            foreach (array_keys($page) as $id) {
                if ($done + $failed > 0 && time() >= $until) {
                    return new DeletedWidgetCleanupResult($done, $failed, $afterId);
                }
                $afterId = $id;
                if ($dryRun || $this->attempt('session', $id, fn () => $this->eraseSession($id, $inUse))) {
                    ++$done;
                    continue;
                }
                ++$failed;
            }
        }

        return new DeletedWidgetCleanupResult($done, $failed, null);
    }

    /**
     * @param list<int> $inUse chats that a session of an existing widget uses
     */
    private function eraseSession(int $id, array $inUse): void
    {
        // The job of the widget and the hourly run can come to the same row at
        // once. One of them does it; both would end in a deadlock.
        $lock = $this->locks->createLock('deleted-widget-session-'.$id, self::LOCK_SECONDS);
        if (!$lock->acquire()) {
            return;
        }
        try {
            $this->eraseLockedSession($id, $inUse);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param list<int> $inUse
     */
    private function eraseLockedSession(int $id, array $inUse): void
    {
        $session = $this->sessions->find($id);
        if (!$session instanceof WidgetSession) {
            return;
        }

        if ($session->isForgotten()) {
            // Emptied a moment ago by the other run: its hour is not over.
            if (max($session->getLastMessage(), $session->getCreated()) < time() - self::ROW_KEPT_SECONDS) {
                $this->erasure->deleteUploads([$session], 0);
                $this->sessions->remove($session, true);
            }

            return;
        }

        $chat = $this->ownChat($session, $inUse);
        // The hour starts now, also for a visitor who wrote long ago: one who
        // came back this minute may have a message on its way.
        $session->setLastMessage(time());
        // The widget is gone; its chat still names the account it belonged to.
        $this->erasure->erase($session, $chat, $chat?->getUserId() ?? 0);
    }

    /**
     * Earlier releases took the chat id from the browser, so an old session
     * can name a chat that is not its own: an ordinary chat of the owner, or
     * one of another widget. Neither is touched.
     *
     * @param list<int> $inUse
     */
    private function ownChat(WidgetSession $session, array $inUse): ?Chat
    {
        $chatId = $session->getChatId();
        if (null === $chatId || \in_array((int) $chatId, $inUse, true)) {
            return null;
        }
        $chat = $this->chats->find($chatId);

        return $chat instanceof Chat && WidgetSessionErasure::CHAT_SOURCE === $chat->getSource() ? $chat : null;
    }

    /**
     * @return int how many could not be deleted
     */
    private function sweepUploads(int $until): int
    {
        $failed = 0;
        $afterId = 0;
        while ([] !== $page = $this->uploads->idsWithoutSessionAfter($afterId, time() - self::ROW_KEPT_SECONDS, self::PAGE_SIZE)) {
            foreach ($page as $id) {
                if (time() >= $until) {
                    return $failed;
                }
                $afterId = $id;
                if (!$this->attempt('upload', $id, fn () => $this->eraseUpload($id))) {
                    ++$failed;
                }
            }
        }

        return $failed;
    }

    private function eraseUpload(int $id): void
    {
        $file = $this->uploads->find($id);
        if ($file instanceof File) {
            $this->uploadDeletion->delete($file);
        }
    }

    /**
     * @param \Closure(): void $delete
     */
    private function attempt(string $what, int $id, \Closure $delete): bool
    {
        try {
            $delete();

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Clean-up of a deleted widget failed', ['what' => $what, 'id' => $id, 'error' => $e->getMessage()]);

            return false;
        } finally {
            // A row that fails every hour must not keep the rows after it from being deleted.
            $this->recovery->betweenRows();
        }
    }
}
