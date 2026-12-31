<?php

namespace App\Repository;

use App\Entity\Message;
use App\Entity\MessageMeta;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

class MessageRepository extends ServiceEntityRepository
{
    private const FIRST_TEXTS_CHUNK = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Message::class);
    }

    public function findByTrackingId(int $trackingId): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.trackingId = :trackingId')
            ->setParameter('trackingId', $trackingId)
            ->orderBy('m.unixTimestamp', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Distinct two-letter language codes from this user's recent messages,
     * not from what others wrote in their chats.
     * `NN` is the "not yet detected" placeholder and is not a language they speak.
     *
     * @return list<string>
     */
    public function findRecentLanguageCodes(int $userId, int $limit = 20): array
    {
        /** @var list<mixed> $rows */
        $rows = $this->createQueryBuilder('m')
            ->select('m.language')
            ->where('m.userId = :userId')
            ->andWhere('m.authorId IS NULL OR m.authorId = :userId')
            ->andWhere('m.language NOT IN (:ignored)')
            ->setParameter('userId', $userId)
            ->setParameter('ignored', ['NN', ''])
            ->orderBy('m.unixTimestamp', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        $codes = [];
        foreach ($rows as $code) {
            if (!is_string($code)) {
                continue;
            }
            $code = strtolower($code);
            if (1 === preg_match('/^[a-z]{2}$/', $code) && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public function findRecentByUser(int $userId, int $limit = 10): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.userId = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('m.unixTimestamp', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Find conversation thread for a message (based on TrackId and time window).
     */
    public function findThread(Message $message, int $limit = 20, int $timeWindowSeconds = 1200): array
    {
        $cutoffTime = $message->getUnixTimestamp() - $timeWindowSeconds;

        return $this->createQueryBuilder('m')
            ->where('m.trackId = :trackId')
            ->andWhere('m.unixTimestamp >= :cutoff')
            ->andWhere('m.unixTimestamp < :currentTime')
            ->andWhere('m.id != :currentId')
            ->setParameter('trackId', $message->getTrackId())
            ->setParameter('cutoff', $cutoffTime)
            ->setParameter('currentTime', $message->getUnixTimestamp())
            ->setParameter('currentId', $message->getId())
            ->orderBy('m.unixTimestamp', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Find conversation history for context (legacy - uses trackingId).
     *
     * Used as fallback when chatId is not available (backward compatibility).
     * For new code with chatId, use findChatHistory() instead.
     *
     * Returns the NEWEST $limit messages of the thread, oldest first, so a
     * long thread yields the turns the current question continues rather than
     * its first ten messages. $excludeMessageId leaves the message being
     * answered out, exactly like findChatHistory().
     *
     * @return list<Message>
     */
    public function findConversationHistory(int $userId, string $trackingId, int $limit = 10, ?int $excludeMessageId = null): array
    {
        $qb = $this->createQueryBuilder('m')
            ->where('m.userId = :userId')
            ->andWhere('m.trackingId = :trackingId')
            ->setParameter('userId', $userId)
            ->setParameter('trackingId', $trackingId)
            ->orderBy('m.unixTimestamp', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limit);

        if (null !== $excludeMessageId) {
            $qb->andWhere('m.id != :excludeId')
                ->setParameter('excludeId', $excludeMessageId);
        }

        /** @var list<Message> $newestFirst */
        $newestFirst = $qb->getQuery()->getResult();

        return array_reverse($newestFirst);
    }

    /**
     * Find chat history from a specific chat window with intelligent limit.
     *
     * Retrieves the most recent messages from a chat, with adaptive limit
     * based on message length to optimize context window usage.
     *
     * Ownership is enforced by joining the Chat entity and filtering on
     * chat.userId, so the $userId parameter remains meaningful as a
     * safe-by-default guard against IDOR. Individual Message.userId values
     * may differ within a chat (e.g. WhatsApp anonymous flow), and all
     * are returned as long as the chat belongs to the given user.
     *
     * The hidden request of a "Continue response" is no turn of the
     * conversation. Counted here, it would be the newest row and push the
     * answer being continued out of the caps, and the model would go on from
     * a summary of that answer instead of its end. Nor is a message that
     * waits for its answer, or that gets none.
     *
     * @param int          $userId           Owner of the chat (verified via Chat.userId)
     * @param int          $chatId           Chat ID to get messages from
     * @param int          $maxMessages      Maximum number of messages (default: 30)
     * @param int          $maxTotalChars    Maximum total characters across all messages (default: 15000)
     * @param int|null     $excludeMessageId Skip this id before applying caps (the just-persisted IN row)
     * @param Message|null $before           Only messages strictly before this one, cut before the caps apply
     *
     * @return array Array of Message entities, ordered oldest first
     */
    public function findChatHistory(
        int $userId,
        int $chatId,
        int $maxMessages = 30,
        int $maxTotalChars = 15000,
        ?int $excludeMessageId = null,
        ?Message $before = null,
    ): array {
        $qb = $this->createQueryBuilder('m')
            ->join('m.chat', 'c')
            ->where('m.chatId = :chatId')
            ->andWhere('c.userId = :userId')
            ->andWhere("m.direction != 'IN' OR m.topic != :continueTopic")
            ->andWhere('m.status NOT IN (:leftOut)')
            ->setParameter('chatId', $chatId)
            ->setParameter('userId', $userId)
            ->setParameter('continueTopic', Message::CONTINUE_TOPIC)
            ->setParameter('leftOut', Message::NOT_FOR_THE_MODEL)
            ->orderBy('m.unixTimestamp', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($maxMessages);

        if (null !== $excludeMessageId) {
            $qb->andWhere('m.id != :excludeId')
                ->setParameter('excludeId', $excludeMessageId);
        }
        if (null !== $before) {
            $qb->andWhere('m.unixTimestamp < :beforeTs OR (m.unixTimestamp = :beforeTs AND m.id < :beforeId)')
                ->setParameter('beforeTs', $before->getUnixTimestamp())
                ->setParameter('beforeId', (int) $before->getId());
        }

        $messages = $qb->getQuery()->getResult();

        // Apply character limit: keep newest messages that fit within total char limit.
        // Only message text counts — file bodies are clipped later in ChatHandler
        // and must not evict prior turns from the conversation window.
        $result = [];
        $totalChars = 0;

        foreach ($messages as $message) {
            $messageLength = strlen($message->getText());

            // Stop if adding this message would exceed char limit
            // (but always include at least 1 message)
            if (count($result) > 0 && ($totalChars + $messageLength) > $maxTotalChars) {
                break;
            }

            $result[] = $message;
            $totalChars += $messageLength;
        }

        // Reverse to get oldest first (for proper conversation order)
        return array_reverse($result);
    }

    /**
     * True when a message of this chat cites the chunk id in rag_sources.
     * A substring hit is not enough: the id must be that source's chunkId.
     */
    public function chatCitesChunk(int $chatId, string $chunkId): bool
    {
        if ($chatId <= 0 || '' === $chunkId) {
            return false;
        }

        $values = $this->getEntityManager()->createQueryBuilder()
            ->select('meta.metaValue')
            ->from(MessageMeta::class, 'meta')
            ->innerJoin(Message::class, 'message', 'WITH', 'message.id = meta.messageId')
            ->where('message.chatId = :chatId')
            ->andWhere('meta.metaKey = :metaKey')
            ->setParameter('chatId', $chatId)
            ->setParameter('metaKey', 'rag_sources')
            ->getQuery()
            ->getSingleColumnResult();

        foreach ($values as $raw) {
            if (!is_string($raw) || !str_contains($raw, $chunkId)) {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $row) {
                if (is_array($row) && (string) ($row['chunkId'] ?? '') === $chunkId) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Id of the newest message in a chat that sits strictly before the given
     * one in the {@see findChatHistory()} ordering (unixTimestamp, then id).
     *
     * Lets {@see \App\Service\Message\ConversationSummaryService} identify the
     * boundary of the older span with a single indexed row read when the
     * verbatim tail consumed the whole loaded window, instead of hydrating the
     * entire chat just to look at one id.
     *
     * @param int $userId Owner of the chat (verified via Chat.userId)
     */
    public function findIdBefore(int $userId, int $chatId, int $beforeId, int $beforeTimestamp): ?int
    {
        $row = $this->createQueryBuilder('m')
            ->select('m.id')
            ->join('m.chat', 'c')
            ->where('m.chatId = :chatId')
            ->andWhere('c.userId = :userId')
            ->andWhere('m.unixTimestamp < :ts OR (m.unixTimestamp = :ts AND m.id < :id)')
            ->setParameter('chatId', $chatId)
            ->setParameter('userId', $userId)
            ->setParameter('ts', $beforeTimestamp)
            ->setParameter('id', $beforeId)
            ->orderBy('m.unixTimestamp', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return is_array($row) && isset($row['id']) ? (int) $row['id'] : null;
    }

    /**
     * Messages of a chat whose id is strictly after {@see $afterId} and at most
     * {@see $upToIdInclusive}, chronological. Used by the rolling-summary hot
     * path to append a small raw gap when the async store is one turn behind.
     *
     * @return list<Message>
     */
    /**
     * @return list<Message> chronological (oldest first)
     */
    public function findMessagesBetween(int $userId, int $chatId, int $afterId, int $upToIdInclusive, ?int $newestLimit = null): array
    {
        if ($afterId >= $upToIdInclusive) {
            return [];
        }

        $qb = $this->createQueryBuilder('m')
            ->join('m.chat', 'c')
            ->where('m.chatId = :chatId')
            ->andWhere('c.userId = :userId')
            ->andWhere('m.id > :afterId')
            ->andWhere('m.id <= :upToId')
            ->andWhere('m.status NOT IN (:leftOut)')
            ->setParameter('leftOut', [Message::STATUS_HIDDEN, ...Message::NOT_FOR_THE_MODEL])
            ->setParameter('chatId', $chatId)
            ->setParameter('userId', $userId)
            ->setParameter('afterId', $afterId)
            ->setParameter('upToId', $upToIdInclusive);

        if (null !== $newestLimit && $newestLimit > 0) {
            $qb->orderBy('m.unixTimestamp', 'DESC')
                ->addOrderBy('m.id', 'DESC')
                ->setMaxResults($newestLimit);

            /** @var list<Message> $rows */
            $rows = $qb->getQuery()->getResult();

            return array_reverse($rows);
        }

        $qb->orderBy('m.unixTimestamp', 'ASC')
            ->addOrderBy('m.id', 'ASC');

        /** @var list<Message> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    /**
     * Ids of all messages in a chat, regardless of author. Used by share-revoke
     * cleanup to find feedback entries derived from the conversation.
     *
     * @return list<int>
     */
    public function findIdsByChatId(int $chatId): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('m.id')
            ->where('m.chatId = :chatId')
            ->setParameter('chatId', $chatId)
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): int => (int) reset($row), $rows);
    }

    /**
     * Find all messages for a chat, ordered chronologically. No character or count limits.
     * Used for summary analysis where we need the complete conversation.
     *
     * Ownership is enforced by joining Chat and filtering on chat.userId.
     *
     * @return Message[]
     */
    public function findAllByChatId(int $userId, int $chatId): array
    {
        return $this->createQueryBuilder('m')
            ->join('m.chat', 'c')
            ->where('m.chatId = :chatId')
            ->andWhere('c.userId = :userId')
            ->setParameter('chatId', $chatId)
            ->setParameter('userId', $userId)
            ->orderBy('m.unixTimestamp', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Count messages in a chat with optional direction / time / status filters.
     *
     * Used by the widget session quota check (visitor-only, time-windowed) and by
     * the export service to derive ground-truth message counts independently of
     * the {@see \App\Entity\WidgetSession::$messageCount} cache.
     *
     * @param int|null    $chatId         Chat ID; returns 0 when null (no chat attached yet)
     * @param string|null $direction      Filter by 'IN' or 'OUT' (null = all)
     * @param int|null    $sinceTimestamp Inclusive lower bound on `BUNIXTIMES` (null = no lower bound)
     * @param bool        $excludeFailed  Exclude failed turns ({@see Message::STATUS_FAILED}, default true).
     *                                    A row an earlier release stored as `error` stays counted: the
     *                                    session counter beside this count was never stepped down for it.
     */
    public function countByChatId(
        ?int $chatId,
        ?string $direction = null,
        ?int $sinceTimestamp = null,
        bool $excludeFailed = true,
    ): int {
        if (null === $chatId) {
            return 0;
        }

        $qb = $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->where('m.chatId = :chatId')
            ->andWhere('m.status <> :hidden')
            ->setParameter('chatId', $chatId)
            ->setParameter('hidden', Message::STATUS_HIDDEN);

        if (null !== $direction) {
            $qb->andWhere('m.direction = :direction')
                ->setParameter('direction', $direction);
        }

        if (null !== $sinceTimestamp) {
            $qb->andWhere('m.unixTimestamp >= :since')
                ->setParameter('since', $sinceTimestamp);
        }

        if ($excludeFailed) {
            $qb->andWhere('m.status <> :failed')
                ->setParameter('failed', Message::STATUS_FAILED);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Bulk variant of {@see countByChatId()} for use in list/export views.
     *
     * Returns a map of chatId => count so callers can avoid the N+1 query pattern
     * when annotating a list of sessions with their real message counts.
     *
     * @param int[] $chatIds
     *
     * @return array<int, int>
     */
    public function countByChatIds(array $chatIds, bool $excludeFailed = true): array
    {
        if ([] === $chatIds) {
            return [];
        }

        $qb = $this->createQueryBuilder('m')
            ->select('IDENTITY(m.chat) AS chat_id, COUNT(m.id) AS cnt')
            ->where('m.chatId IN (:chatIds)')
            ->setParameter('chatIds', $chatIds)
            ->groupBy('m.chatId');

        if ($excludeFailed) {
            $qb->andWhere('m.status <> :failed')
                ->setParameter('failed', Message::STATUS_FAILED);
        }

        $rows = $qb->getQuery()->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['chat_id']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /** The question an answer replies to: the person's message of the same turn, or else the one right before it in its chat. */
    public function findQuestionBefore(Message $message): ?Message
    {
        $before = $this->createQueryBuilder('m')
            ->addSelect('CASE WHEN m.trackingId = :track AND COALESCE(m.authorId, m.userId) = :person THEN 0 ELSE 1 END AS HIDDEN otherTurn')
            ->andWhere('m.chatId = :chat')
            ->andWhere('m.direction = :in')
            ->andWhere('m.id < :id')
            ->setParameter('chat', $message->getChatId())
            ->setParameter('in', 'IN')
            ->setParameter('id', $message->getId())
            ->setParameter('track', $message->getTrackingId())
            ->setParameter('person', Message::personOf($message))
            ->orderBy('otherTurn')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $before instanceof Message ? $before : null;
    }

    public function findUserFileMessage(int $messageId, int $userId): ?Message
    {
        return $this->findOneBy([
            'id' => $messageId,
            'userId' => $userId,
            'file' => 1,
        ]);
    }

    /**
     * Keyset-paginated scan of messages that carry a file on the legacy
     * BFILEPATH column (file=1, non-empty path) with id greater than $afterId.
     * Used by app:files:backfill-media to heal generated media that never got a
     * BFILES row (03_file-management.md §3.2).
     *
     * @return Message[]
     */
    public function findFileMessagesAfter(int $afterId, int $limit): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.file = 1')
            ->andWhere("m.filePath != ''")
            ->andWhere('m.id > :afterId')
            ->setParameter('afterId', $afterId)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Keyset batch of messages eligible for the message-digest job: the
     * {@see digestCandidates()} rows older than the quiet period.
     *
     * @param int|null $liveChatId When set, the quiet cutoff applies only to this
     *                             chat; messages in other chats are indexable immediately
     *
     * @return Message[] ordered oldest-first
     */
    public function findDigestCandidates(
        int $userId,
        int $afterId,
        int $beforeUnix,
        int $limit,
        ?int $sinceUnix = null,
        ?int $liveChatId = null,
    ): array {
        $qb = $this->digestCandidates($userId, $afterId)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults($limit);

        if (null !== $liveChatId && $liveChatId > 0) {
            // Other chats have already been left — do not wait for QUIET_SECONDS.
            // The extra outer parens are load-bearing: Doctrine andWhere()
            // concatenates with AND and does not wrap the expression, so an
            // ungrouped OR would let `unixTimestamp < :beforeUnix` bypass
            // the user / cursor / source predicates.
            $qb->andWhere('((m.chatId IS NOT NULL AND m.chatId != :liveChatId) OR m.unixTimestamp < :beforeUnix)')
                ->setParameter('liveChatId', $liveChatId)
                ->setParameter('beforeUnix', $beforeUnix);
        } else {
            $qb->andWhere('m.unixTimestamp < :beforeUnix')
                ->setParameter('beforeUnix', $beforeUnix);
        }

        if (null !== $sinceUnix) {
            $qb->andWhere('m.unixTimestamp >= :sinceUnix')
                ->setParameter('sinceUnix', $sinceUnix);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Smallest message id above `$afterId` that matches the digest candidate
     * content and source predicates but was excluded only by the quiet-window
     * predicate of {@see findDigestCandidates()}.
     *
     * With a live chat, that predicate excludes only young live-chat rows and
     * young chat-less rows, so older history can still move the cursor.
     * The outer parentheses on the live-chat form are load-bearing: Doctrine
     * andWhere() concatenates with AND and does not wrap the expression, so
     * an ungrouped OR would bypass the user, cursor, and source predicates.
     */
    public function lowestSkippedDigestCandidateId(
        int $userId,
        int $afterId,
        int $beforeUnix,
        ?int $sinceUnix = null,
        ?int $liveChatId = null,
    ): ?int {
        $qb = $this->digestCandidates($userId, $afterId)->select('MIN(m.id)');

        if (null !== $liveChatId && $liveChatId > 0) {
            $qb->andWhere('((m.chatId IS NULL OR m.chatId = :liveChatId) AND m.unixTimestamp >= :beforeUnix)')
                ->setParameter('liveChatId', $liveChatId)
                ->setParameter('beforeUnix', $beforeUnix);
        } else {
            $qb->andWhere('m.unixTimestamp >= :beforeUnix')
                ->setParameter('beforeUnix', $beforeUnix);
        }

        if (null !== $sinceUnix) {
            $qb->andWhere('m.unixTimestamp >= :sinceUnix')
                ->setParameter('sinceUnix', $sinceUnix);
        }

        $value = $qb->getQuery()->getSingleScalarResult();

        return null === $value || '' === $value ? null : (int) $value;
    }

    /**
     * The content and source predicates of a digest candidate: owned by the
     * user, above the digest cursor, with some text to digest, not part of a
     * failed turn, NOT part of a widget/guest chat (those belong to
     * anonymous visitors, not the account owner's own history), and neither
     * in a project chat nor written in one (a project keeps to itself).
     */
    private function digestCandidates(int $userId, int $afterId): QueryBuilder
    {
        return $this->createQueryBuilder('m')
            ->where('m.userId = :userId')
            ->andWhere('m.id > :afterId')
            ->andWhere("(m.text != '' OR m.fileText != '')")
            ->andWhere('m.topic != :failedTopic')
            ->andWhere('m.status <> :hidden')
            ->setParameter('hidden', Message::STATUS_HIDDEN)
            ->andWhere(
                'm.chatId IS NULL OR m.chatId NOT IN (
                    SELECT c.id FROM App\Entity\Chat c WHERE c.source IN (:excludedSources) OR c.projectId IS NOT NULL
                )'
            )
            ->andWhere('NOT EXISTS (SELECT pm.id FROM App\Entity\MessageMeta pm WHERE pm.message = m AND pm.metaKey = :projectMark)')
            ->setParameter('projectMark', MessageMeta::KEY_PROJECT)
            ->setParameter('userId', $userId)
            ->setParameter('afterId', $afterId)
            ->setParameter('failedTopic', Message::FAILED_TOPIC)
            ->setParameter('excludedSources', ['widget', 'guest']);
    }

    /**
     * Distinct owners of messages — the candidate set for the digest job.
     * Cheap (indexed BUSERID) compared to walking the whole users table.
     *
     * @return list<int>
     */
    public function findDistinctUserIds(): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('DISTINCT m.userId')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $rows);
    }

    /**
     * Map a set of message ids to their owning chat id (BCHATID), skipping
     * messages that are not attached to a chat. Used by the file manager to
     * deep-link a generated artefact to the exact conversation it came from
     * (the file row only carries the message id).
     *
     * @param int[] $messageIds
     *
     * @return array<int, int> messageId => chatId
     */
    public function findChatIdsByMessageIds(array $messageIds): array
    {
        if (empty($messageIds)) {
            return [];
        }

        $rows = $this->createQueryBuilder('m')
            ->select('m.id AS mid, m.chatId AS cid')
            ->where('m.id IN (:ids)')
            ->andWhere('m.chatId IS NOT NULL')
            ->setParameter('ids', $messageIds)
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['mid']] = (int) $row['cid'];
        }

        return $map;
    }

    /**
     * Chats whose messages carry this file through the message↔file link.
     *
     * Used by IAM to decide whether a foreign file reaches a user through a
     * conversation share; the file row alone may not point at a message.
     *
     * @return list<int>
     */
    public function findChatIdsByFileId(int $fileId): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('DISTINCT m.chatId AS cid')
            ->innerJoin('m.files', 'f')
            ->where('f.id = :fileId')
            ->andWhere('m.chatId IS NOT NULL')
            ->setParameter('fileId', $fileId)
            ->getQuery()
            ->getResult();

        return array_values(array_map(static fn (array $row): int => (int) $row['cid'], $rows));
    }

    public function flush(): void
    {
        $this->getEntityManager()->flush();
    }

    /**
     * Save message.
     */
    public function save(Message $message, bool $flush = true): void
    {
        $this->getEntityManager()->persist($message);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Find latest incoming email message by external message ID and sender.
     *
     * This is used for webhook idempotency to prevent duplicate email processing
     * when upstream providers retry delivery.
     */
    public function findLatestIncomingEmailByExternalId(string $externalMessageId, string $fromEmail): ?Message
    {
        return $this->createQueryBuilder('m')
            ->innerJoin('m.metadata', 'externalMeta', 'WITH', 'externalMeta.metaKey = :externalKey')
            ->innerJoin('m.metadata', 'fromMeta', 'WITH', 'fromMeta.metaKey = :fromKey')
            ->innerJoin('m.metadata', 'channelMeta', 'WITH', 'channelMeta.metaKey = :channelKey')
            ->where('LOWER(externalMeta.metaValue) = :externalMessageId')
            ->andWhere('LOWER(fromMeta.metaValue) = :fromEmail')
            ->andWhere('LOWER(channelMeta.metaValue) = :channel')
            ->andWhere('m.messageType = :messageType')
            ->andWhere('m.direction = :direction')
            ->setParameter('externalKey', 'external_id')
            ->setParameter('fromKey', 'from_email')
            ->setParameter('channelKey', 'channel')
            ->setParameter('externalMessageId', $externalMessageId)
            ->setParameter('fromEmail', $fromEmail)
            ->setParameter('channel', 'email')
            ->setParameter('messageType', 'MAIL')
            ->setParameter('direction', 'IN')
            ->orderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The inbound row a Telegram update already stored, so a retried worker
     * job neither answers the same message twice nor leaves it unanswered.
     */
    public function findTelegramUpdate(int $userId, string $metaKey, string $updateKey): ?Message
    {
        $result = $this->createQueryBuilder('m')
            ->innerJoin('m.metadata', 'updateMeta', 'WITH', 'updateMeta.metaKey = :metaKey')
            ->where('m.userId = :userId')
            ->andWhere('m.messageType = :messageType')
            ->andWhere('m.direction = :direction')
            ->andWhere('updateMeta.metaValue = :updateKey')
            ->setParameter('metaKey', $metaKey)
            ->setParameter('userId', $userId)
            ->setParameter('messageType', 'TGRM')
            ->setParameter('direction', 'IN')
            ->setParameter('updateKey', $updateKey)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Message ? $result : null;
    }

    /**
     * The owner's stored Telegram message for a Telegram message id in one
     * Telegram chat.
     */
    public function findTelegramInbound(int $userId, string $tgChatId, string $externalId): ?Message
    {
        $result = $this->createQueryBuilder('m')
            ->innerJoin('m.metadata', 'externalMeta', 'WITH', 'externalMeta.metaKey = :externalKey AND externalMeta.metaValue = :externalId')
            ->innerJoin('m.metadata', 'chatMeta', 'WITH', 'chatMeta.metaKey = :chatKey AND chatMeta.metaValue = :tgChatId')
            ->where('m.userId = :userId')
            ->andWhere('m.messageType = :messageType')
            ->andWhere('m.direction = :direction')
            ->setParameter('externalKey', 'external_id')
            ->setParameter('externalId', $externalId)
            ->setParameter('chatKey', 'tg_chat_id')
            ->setParameter('tgChatId', $tgChatId)
            ->setParameter('userId', $userId)
            ->setParameter('messageType', 'TGRM')
            ->setParameter('direction', 'IN')
            ->orderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Message ? $result : null;
    }

    /**
     * The current bot answer to one Telegram inbound message: the newest
     * reply that was not replaced by a later one.
     */
    public function findTelegramAnswer(int $userId, int $inboundId): ?Message
    {
        $result = $this->createQueryBuilder('m')
            ->innerJoin('m.metadata', 'replyMeta', 'WITH', 'replyMeta.metaKey = :replyKey AND replyMeta.metaValue = :inboundId')
            ->leftJoin('m.metadata', 'supersededMeta', 'WITH', 'supersededMeta.metaKey = :supersededKey')
            ->where('m.userId = :userId')
            ->andWhere('m.messageType = :messageType')
            ->andWhere('m.direction = :direction')
            ->andWhere('supersededMeta.id IS NULL')
            ->setParameter('replyKey', 'tg_reply_to')
            ->setParameter('inboundId', (string) $inboundId)
            ->setParameter('supersededKey', 'superseded_by')
            ->setParameter('userId', $userId)
            ->setParameter('messageType', 'TGRM')
            ->setParameter('direction', 'OUT')
            ->orderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Message ? $result : null;
    }

    public function hasInboundAfter(int $chatId, int $messageId): bool
    {
        $count = $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->where('m.chatId = :chatId')
            ->andWhere('m.direction = :direction')
            ->andWhere('m.id > :messageId')
            ->setParameter('chatId', $chatId)
            ->setParameter('direction', 'IN')
            ->setParameter('messageId', $messageId)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * Find a recent incoming email by deterministic fingerprint.
     *
     * Used as a fallback idempotency strategy when external message ID is missing.
     */
    public function findRecentIncomingEmailByFingerprint(string $fingerprint, int $withinSeconds = 180): ?Message
    {
        $cutoff = time() - max(1, $withinSeconds);

        return $this->createQueryBuilder('m')
            ->innerJoin('m.metadata', 'fingerprintMeta', 'WITH', 'fingerprintMeta.metaKey = :fingerprintKey')
            ->innerJoin('m.metadata', 'channelMeta', 'WITH', 'channelMeta.metaKey = :channelKey')
            ->where('fingerprintMeta.metaValue = :fingerprint')
            ->andWhere('LOWER(channelMeta.metaValue) = :channel')
            ->andWhere('m.messageType = :messageType')
            ->andWhere('m.direction = :direction')
            ->andWhere('m.unixTimestamp >= :cutoff')
            ->setParameter('fingerprintKey', 'email_fingerprint')
            ->setParameter('channelKey', 'channel')
            ->setParameter('fingerprint', $fingerprint)
            ->setParameter('channel', 'email')
            ->setParameter('messageType', 'MAIL')
            ->setParameter('direction', 'IN')
            ->setParameter('cutoff', $cutoff)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Check if a file is attached to any message in a specific chat.
     *
     * Used for security validation in widget file downloads.
     */
    public function isFileInChat(int $chatId, int $fileId): bool
    {
        $result = $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->innerJoin('m.files', 'f')
            ->where('m.chatId = :chatId')
            ->andWhere('f.id = :fileId')
            ->setParameter('chatId', $chatId)
            ->setParameter('fileId', $fileId)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $result > 0;
    }

    /**
     * Get the last message for each of the given chat IDs.
     *
     * Direction and provider let the session list hide an AI scratchpad
     * without rewriting a visitor or operator message.
     *
     * @param int[] $chatIds
     *
     * @return array<int, array{text: string, direction: string, provider: string}>
     */
    public function getLastMessageTextForChats(array $chatIds): array
    {
        if (empty($chatIds)) {
            return [];
        }

        // Use a subquery to get the max timestamp per chat, then join to get the message
        $conn = $this->getEntityManager()->getConnection();

        // Use MAX(BID) to get the actual last message (BID is auto-increment)
        $sql = '
            SELECT m.BCHATID as chat_id, m.BTEXT as text, m.BDIRECT as direction, m.BPROVIDX as provider
            FROM BMESSAGES m
            INNER JOIN (
                SELECT BCHATID, MAX(BID) as max_id
                FROM BMESSAGES
                WHERE BCHATID IN (?)
                GROUP BY BCHATID
            ) latest ON m.BCHATID = latest.BCHATID AND m.BID = latest.max_id
            WHERE m.BCHATID IN (?)
        ';

        $result = $conn->executeQuery(
            $sql,
            [$chatIds, $chatIds],
            [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER]
        );

        $messages = [];
        foreach ($result->fetchAllAssociative() as $row) {
            $messages[(int) $row['chat_id']] = [
                'text' => (string) $row['text'],
                'direction' => (string) $row['direction'],
                'provider' => (string) $row['provider'],
            ];
        }

        return $messages;
    }

    /**
     * Find the most recent inbound message for a given chat and channel.
     *
     * Used to retrieve contact metadata (e.g. phone number, phone_number_id)
     * for forwarding responses to external channels like WhatsApp.
     */
    public function findLatestInboundByChannel(int $chatId, string $channel): ?Message
    {
        return $this->createQueryBuilder('m')
            ->innerJoin('m.metadata', 'channelMeta', 'WITH', 'channelMeta.metaKey = :channelKey')
            ->where('m.chatId = :chatId')
            ->andWhere('m.direction = :direction')
            ->andWhere('channelMeta.metaValue = :channel')
            ->setParameter('channelKey', 'channel')
            ->setParameter('chatId', $chatId)
            ->setParameter('direction', 'IN')
            ->setParameter('channel', $channel)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Chat turns that entered processing/queued and never left — the request
     * that created them is gone (worker restart, lost Messenger message).
     *
     * @param list<string> $statuses
     *
     * @return Message[]
     */
    public function findStaleNonTerminal(int $cutoffUnix, array $statuses, int $limit = 200): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.status IN (:statuses)')
            ->andWhere('m.unixTimestamp < :cutoff')
            ->setParameter('statuses', $statuses, ArrayParameterType::STRING)
            ->setParameter('cutoff', $cutoffUnix)
            ->orderBy('m.unixTimestamp', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The first user-written texts of a chat, oldest first (Smart Search
     * indexes them so an untitled chat is still findable by what was asked).
     * A hidden request ("Continue response") was not written by the user.
     *
     * @return list<string>
     */
    public function findFirstInboundTexts(int $chatId, int $limit): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('m.text')
            ->where('m.chatId = :chatId')
            ->andWhere('m.direction = :direction')
            ->andWhere('m.status <> :hidden')
            ->setParameter('chatId', $chatId)
            ->setParameter('direction', 'IN')
            ->setParameter('hidden', Message::STATUS_HIDDEN)
            ->orderBy('m.unixTimestamp', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(static fn (array $row): string => (string) $row['text'], $rows));
    }

    /**
     * The newest texts one person wrote in a chat, newest first.
     *
     * @return list<string>
     */
    public function findLatestTextsOf(int $personId, int $chatId, int $limit): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('m.text')
            ->where('m.chatId = :chatId')
            ->andWhere('m.direction = :direction')
            ->andWhere('COALESCE(m.authorId, m.userId) = :person')
            ->setParameter('chatId', $chatId)
            ->setParameter('direction', 'IN')
            ->setParameter('person', $personId)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_map(strval(...), $rows));
    }

    /**
     * {@see findFirstInboundTexts()} for many chats in one query per chunk
     * (a full Smart Search re-index would otherwise ask once per chat).
     *
     * @param list<int> $chatIds
     *
     * @return array<int, list<string>> chat id => texts, oldest first
     */
    public function findFirstInboundTextsForChats(array $chatIds, int $perChat): array
    {
        $texts = [];
        foreach (array_chunk(array_values(array_unique($chatIds)), self::FIRST_TEXTS_CHUNK) as $chunk) {
            $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
                <<<'SQL'
                    SELECT BCHATID, BTEXT FROM (
                      SELECT BCHATID, BTEXT,
                        ROW_NUMBER() OVER (PARTITION BY BCHATID ORDER BY BUNIXTIMES ASC, BID ASC) AS RN
                      FROM BMESSAGES
                      WHERE BCHATID IN (:chatIds) AND BDIRECT = 'IN' AND BSTATUS <> :hidden
                    ) ranked
                    WHERE RN <= :perChat
                    ORDER BY BCHATID, RN
                SQL,
                ['chatIds' => $chunk, 'perChat' => $perChat, 'hidden' => Message::STATUS_HIDDEN],
                ['chatIds' => ArrayParameterType::INTEGER, 'perChat' => ParameterType::INTEGER, 'hidden' => ParameterType::STRING],
            );
            foreach ($rows as $row) {
                $texts[(int) $row['BCHATID']][] = (string) $row['BTEXT'];
            }
        }

        return $texts;
    }
}
