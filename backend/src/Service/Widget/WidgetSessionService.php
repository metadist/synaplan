<?php

namespace App\Service\Widget;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\WidgetSession;
use App\Repository\MessageRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Chat\ChatTitleService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Widget Session Management Service.
 *
 * Handles anonymous user sessions for chat widgets.
 *
 * Counter semantics
 * -----------------
 * {@see WidgetSession::$messageCount} is the *true* total of persisted messages on the
 * session's chat (visitor + AI + operator + system + welcome). It is incremented at every
 * persist site and never decremented or reset. The visitor-facing rate quota
 * ({@see DEFAULT_MAX_MESSAGES}) is enforced separately by {@see checkSessionLimit()},
 * which counts visitor messages live from {@see MessageRepository::countByChatId()}
 * within a sliding window of {@see SESSION_EXPIRY_HOURS}. This split fixes a long-standing
 * data-quality bug where the counter showed 0 for human-takeover, internal-mode, expired-
 * resumed, and stream-failed sessions even though messages existed in the database.
 */
final class WidgetSessionService
{
    // Session limits (from BCONFIG table, but with defaults)
    public const DEFAULT_MAX_MESSAGES = 50;         // Visitor messages allowed per quota window
    public const DEFAULT_MAX_PER_MINUTE = 10;       // Messages per minute
    public const DEFAULT_MAX_FILES = 3;             // File uploads per session
    public const SESSION_EXPIRY_HOURS = 24;         // Session expires after 24h of inactivity

    /** The message type of what the widget stores; with direction IN it is a visitor's message. */
    private const VISITOR_MESSAGE_TYPE = 'WDGT';

    /** Meta key of a visitor message: the id of the session that counted it. */
    private const COUNTED_BY = 'widget_session';

    private int $maxMessages = self::DEFAULT_MAX_MESSAGES;
    private int $maxPerMinute = self::DEFAULT_MAX_PER_MINUTE;
    private int $maxFiles = self::DEFAULT_MAX_FILES;

    public function __construct(
        private EntityManagerInterface $em,
        private WidgetSessionRepository $sessionRepository,
        private MessageRepository $messageRepository,
        private ChatTitleService $chatTitleService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Get or create a session for a widget.
     *
     * @param string $widgetId            The widget ID
     * @param string $sessionId           The session ID (will be prefixed with 'test_' if isValidatedTestMode is true)
     * @param bool   $isValidatedTestMode Whether test mode was validated server-side (owner authenticated)
     *
     * @throws InvalidWidgetSessionId when a new session would get an id the widget never sends
     */
    public function getOrCreateSession(string $widgetId, string $sessionId, bool $isValidatedTestMode = false): WidgetSession
    {
        // If validated test mode, ensure session ID has test_ prefix
        // This is the ONLY place where test_ prefix can be added (server-side validated)
        $effectiveSessionId = $isValidatedTestMode ? WidgetSessionId::forTest($sessionId) : $sessionId;

        $session = $this->sessionRepository->findByWidgetAndSession($widgetId, $effectiveSessionId);

        if (!$session) {
            // Sessions stored by earlier releases stay reachable; only a new
            // row has to carry an id of the known shape. A visitor cannot open
            // a test session: it is hidden from the owner and deleted.
            $forgedTest = !$isValidatedTestMode && WidgetSessionId::claimsTest($sessionId);
            if ($forgedTest || !WidgetSessionId::isValid($effectiveSessionId)) {
                throw new InvalidWidgetSessionId();
            }

            $session = new WidgetSession();
            $session->setWidgetId($widgetId);
            $session->setSessionId($effectiveSessionId);
            $this->em->persist($session);
            $this->em->flush();

            $this->logger->info('New widget session created', [
                'widget_id' => $widgetId,
                'session_id' => substr($effectiveSessionId, 0, 12).'...',
                'is_test' => $session->isTest(),
            ]);
        } elseif ($session->isExpired()) {
            // Resume expired session: only extend the expiry window. The chat (BCHATID)
            // and its history live on, so we MUST NOT reset BMESSAGECOUNT/BFILECOUNT —
            // doing so would drop the cached total to 0 while the underlying BMESSAGES
            // rows remain, which is the exact data-quality bug fixed in this revision.
            // The visitor quota is windowed live by checkSessionLimit() instead.
            $session->setExpires(time() + (self::SESSION_EXPIRY_HOURS * 3600));
            $this->em->flush();

            $this->logger->info('Widget session resumed after expiry', [
                'widget_id' => $widgetId,
                'session_id' => substr($effectiveSessionId, 0, 12).'...',
                'message_count' => $session->getMessageCount(),
            ]);
        }

        return $session;
    }

    /**
     * Check if session can send another visitor message (rate limits).
     *
     * Counts visitor messages live from {@see MessageRepository::countByChatId()} within a
     * sliding window of {@see SESSION_EXPIRY_HOURS}, rather than reading the cached
     * `BMESSAGECOUNT`. This is what makes the cache safe to repurpose as a "true total
     * messages" metric without breaking the quota: the quota only counts visitor IN
     * messages from the current 24h window, not operator/AI/system replies.
     *
     * @return array{allowed: bool, reason: string|null, remaining: int, retry_after: int|null, max_messages?: int, max_per_minute?: int}
     */
    public function checkSessionLimit(WidgetSession $session, ?int $maxMessages = null, ?int $maxPerMinute = null): array
    {
        $maxMessages = $maxMessages ?? $this->maxMessages;
        $maxPerMinute = $maxPerMinute ?? $this->maxPerMinute;

        $visitorMessages = $this->countVisitorMessagesInQuotaWindow($session);

        // Check total message limit
        if ($visitorMessages >= $maxMessages) {
            return [
                'allowed' => false,
                'reason' => 'total_limit_reached',
                'remaining' => 0,
                'retry_after' => null,
                'max_messages' => $maxMessages,
            ];
        }

        // Check per-minute limit
        if ($maxPerMinute > 0) {
            $lastMinute = time() - 60;
            if ($session->getLastMessage() >= $lastMinute) {
                $messagesInLastMinute = $this->getMessagesInLastMinute($session);

                if ($messagesInLastMinute >= $maxPerMinute) {
                    $retryAfter = 60 - (time() - $session->getLastMessage());

                    return [
                        'allowed' => false,
                        'reason' => 'rate_limit_exceeded',
                        'remaining' => 0,
                        'retry_after' => $retryAfter,
                        'max_per_minute' => $maxPerMinute,
                    ];
                }
            }
        }

        $remaining = max(0, $maxMessages - $visitorMessages);

        return [
            'allowed' => true,
            'reason' => null,
            'remaining' => $remaining,
            'retry_after' => null,
            'max_messages' => $maxMessages,
        ];
    }

    /**
     * Count visitor IN messages within the current quota window (last
     * {@see SESSION_EXPIRY_HOURS}). Failed messages are excluded so a turn that
     * got no answer does not consume quota; the cached counter is kept consistent
     * with this view by {@see failVisitorMessage()}, which every place that
     * fails a counted visitor message goes through.
     */
    private function countVisitorMessagesInQuotaWindow(WidgetSession $session): int
    {
        $chatId = $session->getChatId();
        if (null === $chatId) {
            return 0;
        }

        $windowStart = time() - (self::SESSION_EXPIRY_HOURS * 3600);

        return $this->messageRepository->countByChatId(
            $chatId,
            'IN',
            $windowStart,
            true,
        );
    }

    /**
     * Increment the cached total-message counter and refresh last-message time.
     *
     * Must be called at every successful message-persist site (visitor flow, AI stream
     * completion, human takeover, internal mode, system messages, welcome message).
     * Does NOT enforce quota — that is decoupled into {@see checkSessionLimit()}.
     *
     * @param bool $flush When false, the caller is responsible for flushing the
     *                    EntityManager. Use this on hot paths that already perform
     *                    other entity updates so all changes flush in one round-trip.
     */
    public function incrementMessageCount(WidgetSession $session, bool $flush = true): void
    {
        $session->incrementMessageCount();
        $session->updateLastMessage();
        if ($flush) {
            $this->em->flush();
        }
    }

    /**
     * Counts a new visitor message on its session and writes on the message
     * which session that was. The caller flushes both with the message.
     *
     * A refund later goes by that note ({@see countedBy()}), not by the
     * chat: earlier releases took the chat id from the browser, so a chat
     * can be named by a session that never counted the message.
     */
    public function countVisitorMessage(WidgetSession $session, Message $message): void
    {
        $this->incrementMessageCount($session, false);
        if (null !== $session->getId()) {
            $message->setMeta(self::COUNTED_BY, (string) $session->getId());
        }
    }

    /**
     * The id of the session that counted this visitor message, or null: a
     * message from before the note was written, or one that is no visitor
     * message, is on no session's count that anybody can name.
     */
    public static function countedBy(Message $message): ?int
    {
        if (!self::isVisitorMessage($message)) {
            return null;
        }
        $id = $message->getMeta(self::COUNTED_BY);

        return null !== $id && ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * Generate an AI summary title for the session after 5 user messages.
     * This should be called asynchronously to not block the response.
     * Note: Only generates if no title exists (preserves manually set titles).
     */
    public function generateTitleIfNeeded(WidgetSession $session, int $ownerId): void
    {
        // Skip if title already exists (includes manually set titles)
        if (null !== $session->getTitle()) {
            $this->logger->debug('Skipping title generation - title already exists', [
                'session_id' => $session->getSessionId(),
                'title' => $session->getTitle(),
            ]);

            return;
        }

        $chatId = $session->getChatId();
        if (!$chatId) {
            $this->logger->debug('Skipping title generation - no chatId');

            return;
        }

        // Count actual user messages from DB (not messageCount, which isn't updated in human mode)
        $messages = $this->messageRepository->findChatHistory($ownerId, $chatId, 20, 50000);
        $userMessages = array_filter($messages, fn ($m) => 'IN' === $m->getDirection());
        $userMessageCount = count($userMessages);

        $this->logger->info('Title generation check', [
            'session_id' => $session->getSessionId(),
            'user_message_count' => $userMessageCount,
            'has_title' => false,
        ]);

        // Only generate title if >= 5 user messages
        if ($userMessageCount < 5) {
            $this->logger->debug('Skipping title generation - not enough user messages', [
                'count' => $userMessageCount,
            ]);

            return;
        }

        $this->logger->info('Proceeding with title generation', [
            'session_id' => $session->getSessionId(),
            'user_message_count' => $userMessageCount,
        ]);

        // Generation itself is shared with the web-chat titles (#1500): same
        // Text Analytics model resolution, same context-free request,
        // same cleanup. Only the trigger and the target column differ.
        $title = $this->chatTitleService->generate(
            $this->chatTitleService->toTurns(array_values($userMessages)),
            $ownerId,
            'WIDGET_TITLE',
        );

        if (null === $title) {
            return;
        }

        // Re-fetch session to check for race condition (another request may have set title)
        $this->em->refresh($session);
        if (null !== $session->getTitle()) {
            $this->logger->debug('Title already set by another process, discarding generated title', [
                'session_id' => substr($session->getSessionId(), 0, 12).'...',
                'existing_title' => $session->getTitle(),
                'discarded_title' => $title,
            ]);

            return;
        }
        if ($session->getChatId() !== $chatId) {
            // The chat was deleted while the model answered; the title was taken from it.
            return;
        }

        $session->setTitle($title);
        $this->em->flush();

        $this->logger->info('Generated AI title for widget session', [
            'session_id' => substr($session->getSessionId(), 0, 12).'...',
            'title' => $title,
        ]);
    }

    /**
     * A visitor message this session counted has failed. It gets the failed
     * status and the cached total goes back down, once per message.
     *
     * The live quota window ({@see countVisitorMessagesInQuotaWindow()}) and
     * the export's bulk count ({@see MessageRepository::countByChatIds()})
     * both skip failed messages, so the cached BMESSAGECOUNT has to as well:
     * otherwise dashboard and export drift apart.
     *
     * The request that owns the message and the reaper can both get here for
     * the same message, in two processes. The database decides it in one
     * statement ({@see WidgetSessionRepository::refundFailedVisitorMessage()}),
     * so the message is refunded once and from the count the row holds then.
     * The session is read again afterwards and is not left changed in memory:
     * a later flush writes no count of its own. A session that was deleted
     * in the meantime has no count; its message is failed all the same. So
     * is a message whose counting session is not known (null): it fails
     * under the same condition, and no count moves.
     *
     * @param WidgetSession|null $session        the session that counted the message; null when it is not known
     * @param string|null        $onlyFromStatus fail the message only while its row still has this status;
     *                                           for a caller that does not own the message. Its copy of the
     *                                           message is read again and has nothing left to write
     *
     * @return bool whether this call failed the message; false when it was failed already or another
     *              worker moved it on first (the message is then read again)
     */
    public function failVisitorMessage(?WidgetSession $session, Message $message, ?string $onlyFromStatus = null): bool
    {
        if (Message::STATUS_FAILED === $message->getStatus()) {
            return false;
        }
        $sessionId = $session?->getId();
        $messageId = $message->getId();
        if (null === $messageId || (null !== $session && null === $sessionId)) {
            // Nothing is stored yet, so nothing was counted.
            $message->setStatus(Message::STATUS_FAILED);

            return true;
        }

        $failed = $this->sessionRepository->refundFailedVisitorMessage($sessionId, $messageId, $onlyFromStatus);
        if ($failed && null === $onlyFromStatus) {
            // The turn that owns the message has more to write on the row; its flush carries the status.
            $message->setStatus(Message::STATUS_FAILED);
        } else {
            // Read, not written a second time: a flush later must not put this status over what the
            // owner of the message wrote in between.
            $this->em->refresh($message);
        }
        if (null !== $session) {
            $this->em->refresh($session);
        }

        return $failed;
    }

    /**
     * A visitor message got its answer and is complete, unless it failed
     * while the answer was written: the reaper gives a turn up after its
     * time and takes the message off the session's count. Such a message
     * stays failed. Completed again it would be answered and uncounted, and
     * a failure after that ({@see failVisitorMessage()}) would take it off
     * the count a second time.
     *
     * The database decides in one statement
     * ({@see WidgetSessionRepository::completeVisitorMessage()}); the message
     * in memory takes the status its row has then, and keeps whatever else
     * the turn changed on it. The turn's flush writes that status once more.
     * Nobody changes the row in between: the reaper fails a visitor message
     * only while its row is still processing or queued.
     *
     * This is for the turn that waited for an answer. A message a person
     * answers ({@see Turn\WidgetConversation::awaitOperator()})
     * is completed in the request that stored it, long before the reaper
     * looks at it.
     *
     * A message that was deleted with its chat in the meantime has no row
     * to take a status from: it is left as it is, and the caller stores no
     * answer to it.
     *
     * @return bool|null whether the message is complete; false when it had failed and stays failed; null when it is gone
     */
    public function completeVisitorMessage(Message $message): ?bool
    {
        $messageId = $message->getId();
        $complete = null === $messageId ? true : $this->sessionRepository->completeVisitorMessage($messageId);
        if (null !== $complete) {
            $message->setStatus($complete ? 'complete' : Message::STATUS_FAILED);
        }

        return $complete;
    }

    /**
     * The sessions that counted these messages when the widget stored them,
     * by session id, read in one query: the session each visitor message
     * names ({@see countedBy()}). Nothing for any other message (an answer,
     * an operator's message, a chat outside the widget), for a visitor
     * message without the note, or for a session that is gone.
     *
     * @param iterable<Message> $messages
     *
     * @return array<int, WidgetSession>
     */
    public function sessionsOfVisitorMessages(iterable $messages): array
    {
        $ids = [];
        foreach ($messages as $message) {
            $id = self::countedBy($message);
            if (null !== $id) {
                $ids[$id] = $id;
            }
        }

        return [] === $ids ? [] : $this->sessionRepository->findByIds(array_values($ids));
    }

    /** Whether the widget counted this message on a session when it stored it. */
    public static function isVisitorMessage(Message $message): bool
    {
        return null !== $message->getChatId() && self::VISITOR_MESSAGE_TYPE === $message->getMessageType() && 'IN' === $message->getDirection();
    }

    public function checkFileUploadLimit(WidgetSession $session, ?int $maxFiles = null): array
    {
        $maxFiles = $maxFiles ?? $this->maxFiles;

        if ($maxFiles <= 0) {
            return [
                'allowed' => true,
                'reason' => null,
                'remaining' => null,
                'max_files' => $maxFiles,
            ];
        }

        if ($session->getFileCount() >= $maxFiles) {
            return [
                'allowed' => false,
                'reason' => 'file_limit_reached',
                'remaining' => 0,
                'max_files' => $maxFiles,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'remaining' => max(0, $maxFiles - $session->getFileCount()),
            'max_files' => $maxFiles,
        ];
    }

    public function incrementFileCount(WidgetSession $session): void
    {
        $session->incrementFileCount();
        $this->em->flush();
    }

    /**
     * Fetch an existing session without modifying it.
     */
    public function getSession(string $widgetId, string $sessionId): ?WidgetSession
    {
        return $this->sessionRepository->findByWidgetAndSession($widgetId, $sessionId);
    }

    /**
     * Attach a chat to the session if not already linked.
     *
     * @param bool $flush when false, the caller is responsible for flushing the
     *                    EntityManager (used to consolidate writes on the hot path)
     */
    public function attachChat(WidgetSession $session, Chat $chat, bool $flush = true): void
    {
        if ($session->getChatId() !== $chat->getId()) {
            $session->setChatId($chat->getId());
            if ($flush) {
                $this->em->flush();
            }
        }
    }

    /**
     * Map chat IDs to widget session metadata.
     *
     * @param array<int> $chatIds
     *
     * @return array<int, array<string, mixed>>
     */
    public function getSessionMapForChats(array $chatIds): array
    {
        $rows = $this->sessionRepository->findSessionsByChatIds($chatIds);

        $map = [];
        foreach ($rows as $row) {
            $chatId = (int) $row['chat_id'];
            $map[$chatId] = [
                'widgetId' => $row['widget_id'],
                'widgetName' => $row['widget_name'] ?? null,
                'sessionId' => $row['session_id'],
                'messageCount' => (int) $row['message_count'],
                'fileCount' => isset($row['file_count']) ? (int) $row['file_count'] : 0,
                'lastMessage' => null !== $row['last_message'] ? (int) $row['last_message'] : null,
                'created' => (int) $row['created'],
                'expires' => (int) $row['expires'],
            ];
        }

        return $map;
    }

    /**
     * Get messages sent in the last minute.
     */
    private function getMessagesInLastMinute(WidgetSession $session): int
    {
        // Simplified: assume 1 message if last message was within the last minute
        // In production, track per-second timestamps in cache
        $lastMinute = time() - 60;

        return $session->getLastMessage() >= $lastMinute ? 1 : 0;
    }

    /**
     * Cleanup expired sessions (run via cron).
     */
    public function cleanupExpiredSessions(): int
    {
        $deleted = $this->sessionRepository->deleteExpiredSessions();

        $this->logger->info('Cleaned up expired widget sessions', [
            'deleted_count' => $deleted,
        ]);

        return $deleted;
    }

    /**
     * Get session statistics for a widget.
     */
    public function getWidgetStats(string $widgetId): array
    {
        $modeCounts = $this->sessionRepository->countSessionsByMode($widgetId);

        return [
            'active_sessions' => $this->sessionRepository->countActiveSessionsByWidget($widgetId),
            'total_messages' => $this->sessionRepository->getTotalMessageCountByWidget($widgetId),
            'ai_sessions' => $modeCounts['ai'],
            'human_sessions' => $modeCounts['human'],
            'waiting_sessions' => $modeCounts['waiting'],
            'internal_sessions' => $modeCounts['internal'],
        ];
    }
}
