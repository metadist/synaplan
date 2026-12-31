<?php

namespace App\Repository;

use App\Entity\Message;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<WidgetSession>
 */
class WidgetSessionRepository extends ServiceEntityRepository
{
    /**
     * Leaves tests out of a list or a count. `LIKE 'test_%'` would also hide
     * a visitor's `testing…`: there `_` stands for any character.
     */
    private const NOT_A_TEST = 'SUBSTRING(ws.sessionId, 1, 5) <> :testPrefix';
    /** The status of a visitor message that got its answer. */
    private const ANSWERED = 'complete';
    private const WRITTEN_AT_ONCE = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WidgetSession::class);
    }

    public function save(WidgetSession $session, bool $flush = false): void
    {
        $this->getEntityManager()->persist($session);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(WidgetSession $session, bool $flush = false): void
    {
        $this->getEntityManager()->remove($session);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @param iterable<WidgetSession> $sessions removed in one flush
     */
    public function removeAll(iterable $sessions): void
    {
        foreach ($sessions as $session) {
            $this->getEntityManager()->remove($session);
        }
        $this->getEntityManager()->flush();
    }

    /**
     * Fails a visitor message and takes it off its session's cached count,
     * in one statement the database decides.
     *
     * The message changes only while it is not failed yet (and, with
     * $onlyFromStatus, only while it still has that status), so of several
     * workers that fail the same message exactly one is told it did. The
     * count goes down by one from what the row holds at that moment, never
     * from a number a worker read earlier, and never below zero.
     *
     * A session that was deleted since the caller read it has no count to
     * take from, and neither has a message no session is known for (null).
     * The message is failed all the same (the join is a left join), under
     * the same condition, so the reaper does not leave it stuck for its
     * next run and does not write over a message that moved on.
     *
     * @param int|null    $sessionId      the session that counted the message; null when it is not known
     * @param string|null $onlyFromStatus the status the caller found the message in; a message
     *                                    another worker moved on since then is left alone
     *
     * @return bool whether this call failed the message
     */
    public function refundFailedVisitorMessage(?int $sessionId, int $messageId, ?string $onlyFromStatus = null): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BMESSAGES m LEFT JOIN BWIDGET_SESSIONS s ON s.BID = :session'
            .' SET m.BSTATUS = :failed, s.BMESSAGECOUNT = GREATEST(s.BMESSAGECOUNT, 1) - 1'
            .' WHERE m.BID = :message AND m.BSTATUS <> :failed'
            .(null !== $onlyFromStatus ? ' AND m.BSTATUS = :from' : '')
        );
        // No session has the id 0, so an unknown session joins nothing.
        $statement->bindValue('session', $sessionId ?? 0, ParameterType::INTEGER);
        $statement->bindValue('message', $messageId, ParameterType::INTEGER);
        $statement->bindValue('failed', Message::STATUS_FAILED);
        if (null !== $onlyFromStatus) {
            $statement->bindValue('from', $onlyFromStatus);
        }

        return $statement->executeStatement() > 0;
    }

    /**
     * Marks a visitor message answered, unless it has failed since it was
     * read.
     *
     * A failed message is off its session's count
     * ({@see refundFailedVisitorMessage()}) and stays failed. An answer that
     * arrives after the turn was given up must not bring the message back:
     * it would be answered and uncounted, and a failure after that would
     * take it off the count a second time.
     *
     * A message whose row is gone was deleted with its chat while the answer
     * was written. That is neither of the two: there is nothing left to
     * answer.
     *
     * @return bool|null whether the message is answered; false when it had failed and stays failed; null when its row is gone
     */
    public function completeVisitorMessage(int $messageId): ?bool
    {
        $connection = $this->getEntityManager()->getConnection();
        $write = $connection->prepare('UPDATE BMESSAGES SET BSTATUS = :complete WHERE BID = :message AND BSTATUS <> :failed');
        $write->bindValue('complete', self::ANSWERED);
        $write->bindValue('message', $messageId, ParameterType::INTEGER);
        $write->bindValue('failed', Message::STATUS_FAILED);
        $write->executeStatement();

        // The driver reports changed rows, so a message that was answered already counts as none.
        // The row is read instead; nothing leaves the failed status, and nobody else fails an answered message.
        $read = $connection->prepare('SELECT BSTATUS FROM BMESSAGES WHERE BID = :message');
        $read->bindValue('message', $messageId, ParameterType::INTEGER);

        $status = $read->executeQuery()->fetchOne();

        return false === $status ? null : Message::STATUS_FAILED !== $status;
    }

    /**
     * Find session by widget ID and session ID.
     */
    public function findByWidgetAndSession(string $widgetId, string $sessionId): ?WidgetSession
    {
        return $this->findOneBy([
            'widgetId' => $widgetId,
            'sessionId' => $sessionId,
        ]);
    }

    /**
     * Whether a session that is not a test uses this chat.
     */
    public function isVisitorChat(int $chatId): bool
    {
        foreach ($this->findBy(['chatId' => $chatId]) as $session) {
            if (!$session->isTest()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sessions the database takes for a test and that had no message since
     * then, in id order. Its comparison ignores case, so the caller asks
     * {@see WidgetSession::isTestId()} before it deletes one.
     *
     * @return array<int, string> session id by row id
     */
    public function idleTestsAfter(int $afterId, int $idleSince, int $limit): array
    {
        $rows = $this->createQueryBuilder('ws')
            ->select('ws.id, ws.sessionId')
            ->where('ws.id > :after')
            ->andWhere('SUBSTRING(ws.sessionId, 1, 5) = :testPrefix')
            ->andWhere('ws.lastMessage < :idleSince')
            ->andWhere('ws.created < :idleSince')
            ->setParameter('after', $afterId)
            ->setParameter('testPrefix', WidgetSession::TEST_PREFIX)
            ->setParameter('idleSince', $idleSince)
            ->orderBy('ws.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'sessionId', 'id');
    }

    /**
     * Sessions whose widget is deleted, in id order: tests, visitors and the
     * owner's internal chats. A row that is empty already
     * ({@see WidgetSession::isForgotten()}) is among them only when it is
     * older than $emptyBefore: until then there is nothing to do for it.
     *
     * @param string|null $widgetId only the sessions of this widget
     *
     * @return array<int, int|null> chat id by row id
     */
    public function ofDeletedWidgetsAfter(int $afterId, int $limit, int $emptyBefore, ?string $widgetId = null): array
    {
        $query = $this->createQueryBuilder('ws')
            ->select('ws.id, ws.chatId')
            ->where('ws.id > :after')
            ->andWhere(sprintf('NOT EXISTS (SELECT w.id FROM %s w WHERE w.widgetId = ws.widgetId)', Widget::class))
            ->andWhere('ws.chatId IS NOT NULL OR ws.messageCount <> 0 OR ws.fileCount <> 0'
                .' OR ws.title IS NOT NULL OR ws.customFieldValues IS NOT NULL'
                .' OR (ws.lastMessage < :emptyBefore AND ws.created < :emptyBefore)')
            ->setParameter('emptyBefore', $emptyBefore)
            ->setParameter('after', $afterId)
            ->orderBy('ws.id', 'ASC')
            ->setMaxResults($limit);
        if (null !== $widgetId) {
            $query->andWhere('ws.widgetId = :widgetId')->setParameter('widgetId', $widgetId);
        }

        return array_column($query->getQuery()->getArrayResult(), 'chatId', 'id');
    }

    /**
     * @param list<int> $chatIds
     *
     * @return list<int> the chats among them that a session of an existing widget uses
     */
    public function chatsOfExistingWidgets(array $chatIds): array
    {
        if ([] === $chatIds) {
            return [];
        }

        return array_map(intval(...), $this->createQueryBuilder('ws')
            ->select('DISTINCT ws.chatId')
            ->where('ws.chatId IN (:chatIds)')
            ->andWhere(sprintf('EXISTS (SELECT w.id FROM %s w WHERE w.widgetId = ws.widgetId)', Widget::class))
            ->setParameter('chatIds', $chatIds)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * @param list<int> $chatIds
     * @param list<int> $rowIds
     *
     * @return list<int> the chats among them that a session outside these rows uses
     */
    public function chatsOfOtherSessions(array $chatIds, array $rowIds): array
    {
        if ([] === $chatIds) {
            return [];
        }

        return array_map(intval(...), $this->createQueryBuilder('ws')
            ->select('DISTINCT ws.chatId')
            ->where('ws.chatId IN (:chatIds)')
            ->andWhere('ws.id NOT IN (:rowIds)')
            ->setParameter('chatIds', $chatIds)
            ->setParameter('rowIds', $rowIds)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * @return list<WidgetSession> the sessions of this chat in the widgets of this account
     */
    public function ofChat(int $chatId, int $widgetOwnerId): array
    {
        return $this->createQueryBuilder('ws')
            ->where('ws.chatId = :chatId')
            ->andWhere(sprintf('EXISTS (SELECT w.id FROM %s w WHERE w.widgetId = ws.widgetId AND w.ownerId = :ownerId)', Widget::class))
            ->setParameter('chatId', $chatId)
            ->setParameter('ownerId', $widgetOwnerId)
            ->getQuery()
            ->getResult();
    }

    /**
     * Empties the sessions of deleted chats, as
     * {@see WidgetSession::forgetContent()} does with a loaded one, and the
     * retired copy of the last message with it: nodes of an earlier release
     * still write that while the installation is updated.
     *
     * The sessions are read first, because no index finds them by their
     * chat: an update that searches for them would hold every row it passes.
     *
     * @param list<int> $chatIds
     */
    public function forgetSessionsOfChats(array $chatIds): void
    {
        if ([] === $chatIds) {
            return;
        }
        $connection = $this->getEntityManager()->getConnection();
        $ids = $connection->executeQuery(
            'SELECT BID FROM BWIDGET_SESSIONS WHERE BCHATID IN (?)',
            [$chatIds],
            [ArrayParameterType::INTEGER],
        )->fetchFirstColumn();

        foreach (array_chunk($ids, self::WRITTEN_AT_ONCE) as $some) {
            $connection->executeStatement(
                'UPDATE BWIDGET_SESSIONS SET BCHATID = NULL, BMESSAGECOUNT = 0, BFILECOUNT = 0, BTITLE = NULL,'
                .' BCUSTOM_FIELD_VALUES = NULL, BIS_FAVORITE = 0, BCOUNTRY = NULL, BMODE = ?, BHUMAN_OPERATOR_ID = NULL,'
                .' BLAST_HUMAN_ACTIVITY = NULL, BLAST_MESSAGE_PREVIEW = NULL'
                .' WHERE BID IN (?) AND BCHATID IN (?)',
                [WidgetSession::MODE_AI, $some, $chatIds],
                [ParameterType::STRING, ArrayParameterType::INTEGER, ArrayParameterType::INTEGER],
            );
        }
    }

    /**
     * Deletes the emptied sessions of a deleted chat. A visitor who went on
     * meanwhile keeps theirs: it has a new chat, or a new upload, which the
     * widget sends before the message it belongs to.
     *
     * @param list<int> $ids
     * @param list<int> $uploadIds the uploads that go with the chat
     */
    public function deleteWithoutChat(array $ids, array $uploadIds): void
    {
        foreach (array_chunk($ids, self::WRITTEN_AT_ONCE) as $some) {
            $this->getEntityManager()->getConnection()->executeStatement(
                'DELETE FROM BWIDGET_SESSIONS WHERE BID IN (?) AND BCHATID IS NULL'
                .' AND NOT EXISTS (SELECT 1 FROM BFILES f WHERE f.BUSERSESSIONID = BWIDGET_SESSIONS.BID AND f.BID NOT IN (?))',
                [$some, [0, ...$uploadIds]],
                [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER],
            );
        }
    }

    /**
     * Delete expired sessions.
     */
    public function deleteExpiredSessions(): int
    {
        return $this->createQueryBuilder('ws')
            ->delete()
            ->where('ws.expires < :now')
            ->setParameter('now', time())
            ->getQuery()
            ->execute();
    }

    /**
     * Count active sessions for a widget.
     *
     * A session is considered "active" if it had activity in the last 5 minutes.
     * Test sessions (session ID starting with 'test_') are excluded.
     */
    public function countActiveSessionsByWidget(string $widgetId): int
    {
        // Active = last message within the last 5 minutes
        $activeThreshold = time() - (5 * 60);

        return $this->createQueryBuilder('ws')
            ->select('COUNT(ws.id)')
            ->where('ws.widgetId = :widgetId')
            ->andWhere('ws.lastMessage > :threshold')
            ->andWhere(self::NOT_A_TEST)
            ->setParameter('widgetId', $widgetId)
            ->setParameter('threshold', $activeThreshold)
            ->setParameter('testPrefix', WidgetSession::TEST_PREFIX)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Count all sessions by mode for a widget.
     * Test sessions are excluded.
     *
     * @return array{ai: int, human: int, waiting: int, internal: int}
     */
    public function countSessionsByMode(string $widgetId): array
    {
        $results = $this->createQueryBuilder('ws')
            ->select('ws.mode, COUNT(ws.id) as cnt')
            ->where('ws.widgetId = :widgetId')
            ->andWhere(self::NOT_A_TEST)
            ->setParameter('widgetId', $widgetId)
            ->setParameter('testPrefix', WidgetSession::TEST_PREFIX)
            ->groupBy('ws.mode')
            ->getQuery()
            ->getArrayResult();

        $counts = ['ai' => 0, 'human' => 0, 'waiting' => 0, 'internal' => 0];
        foreach ($results as $row) {
            $mode = $row['mode'] ?? 'ai'; // null mode defaults to 'ai'
            if (isset($counts[$mode])) {
                $counts[$mode] = (int) $row['cnt'];
            } else {
                // Unknown modes count as 'ai'
                $counts['ai'] += (int) $row['cnt'];
            }
        }

        return $counts;
    }

    /**
     * Count sessions grouped by mode using the same filters as findSessionsByWidget (excluding sort/pagination).
     * Test sessions (session ID starting with 'test_') are excluded.
     *
     * @param array{
     *     status?: string,
     *     mode?: string,
     *     from?: int,
     *     to?: int,
     *     favorite?: bool,
     *     sessionIds?: array<string>
     * } $filters
     *
     * @return array{ai: int, human: int, waiting: int, internal: int}
     */
    public function countSessionsByModeWithFilters(string $widgetId, array $filters): array
    {
        $qb = $this->createQueryBuilder('ws')
            ->select('ws.mode, COUNT(ws.id) AS cnt')
            ->where('ws.widgetId = :widgetId')
            ->andWhere(self::NOT_A_TEST)
            ->setParameter('widgetId', $widgetId)
            ->setParameter('testPrefix', WidgetSession::TEST_PREFIX);

        $this->applyWidgetSessionListFilters($qb, $filters);
        $qb->groupBy('ws.mode');

        $results = $qb->getQuery()->getArrayResult();

        $counts = ['ai' => 0, 'human' => 0, 'waiting' => 0, 'internal' => 0];
        foreach ($results as $row) {
            $mode = $row['mode'] ?? 'ai';
            if (isset($counts[$mode])) {
                $counts[$mode] = (int) $row['cnt'];
            } else {
                $counts['ai'] += (int) $row['cnt'];
            }
        }

        return $counts;
    }

    /**
     * Count sessions matching the same filters as findSessionsByWidget (excluding sort/pagination).
     * Test sessions (session ID starting with 'test_') are excluded.
     *
     * @param array{
     *     status?: string,
     *     mode?: string,
     *     from?: int,
     *     to?: int,
     *     favorite?: bool,
     *     sessionIds?: array<string>
     * } $filters
     */
    public function countSessionsWithFilters(string $widgetId, array $filters): int
    {
        $qb = $this->createQueryBuilder('ws')
            ->select('COUNT(ws.id)')
            ->where('ws.widgetId = :widgetId')
            ->andWhere(self::NOT_A_TEST)
            ->setParameter('widgetId', $widgetId)
            ->setParameter('testPrefix', WidgetSession::TEST_PREFIX);

        $this->applyWidgetSessionListFilters($qb, $filters);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Sum persisted {@see WidgetSession::messageCount} for sessions matching the same filters as findSessionsByWidget.
     * Test sessions (session ID starting with 'test_') are excluded.
     *
     * @param array{
     *     status?: string,
     *     mode?: string,
     *     from?: int,
     *     to?: int,
     *     favorite?: bool,
     *     sessionIds?: array<string>
     * } $filters
     */
    public function sumMessageCountWithFilters(string $widgetId, array $filters): int
    {
        $qb = $this->createQueryBuilder('ws')
            ->select('COALESCE(SUM(ws.messageCount), 0)')
            ->where('ws.widgetId = :widgetId')
            ->andWhere(self::NOT_A_TEST)
            ->setParameter('widgetId', $widgetId)
            ->setParameter('testPrefix', WidgetSession::TEST_PREFIX);

        $this->applyWidgetSessionListFilters($qb, $filters);

        $sum = $qb->getQuery()->getSingleScalarResult();

        return (int) $sum;
    }

    /**
     * Get total message count for a widget.
     * Test sessions (session ID starting with 'test_') are excluded.
     */
    public function getTotalMessageCountByWidget(string $widgetId): int
    {
        return $this->createQueryBuilder('ws')
            ->select('SUM(ws.messageCount)')
            ->where('ws.widgetId = :widgetId')
            ->andWhere(self::NOT_A_TEST)
            ->setParameter('widgetId', $widgetId)
            ->setParameter('testPrefix', WidgetSession::TEST_PREFIX)
            ->getQuery()
            ->getSingleScalarResult() ?? 0;
    }

    /**
     * These sessions by their id, in one query. A session that was deleted
     * is not in the answer.
     *
     * @param list<int> $ids
     *
     * @return array<int, WidgetSession>
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $found = [];
        foreach ($this->findBy(['id' => $ids]) as $session) {
            $found[(int) $session->getId()] = $session;
        }

        return $found;
    }

    /**
     * Fetch widget sessions mapped to the provided chat IDs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findSessionsByChatIds(array $chatIds): array
    {
        if (empty($chatIds)) {
            return [];
        }

        $conn = $this->getEntityManager()->getConnection();

        $sql = '
            SELECT
                ws.BCHATID AS chat_id,
                ws.BWIDGETID AS widget_id,
                ws.BSESSIONID AS session_id,
                ws.BMESSAGECOUNT AS message_count,
                ws.BFILECOUNT AS file_count,
                ws.BLASTMESSAGE AS last_message,
                ws.BCREATED AS created,
                ws.BEXPIRES AS expires,
                w.BNAME AS widget_name
            FROM BWIDGET_SESSIONS ws
            LEFT JOIN BWIDGETS w ON w.BWIDGETID = ws.BWIDGETID
            WHERE ws.BCHATID IN (:chat_ids)
        ';

        return $conn->executeQuery(
            $sql,
            ['chat_ids' => $chatIds],
            ['chat_ids' => ArrayParameterType::INTEGER]
        )->fetchAllAssociative();
    }

    /**
     * Find sessions for a widget with pagination and filtering.
     *
     * @param array{
     *     status?: string,
     *     mode?: string,
     *     from?: int,
     *     to?: int,
     *     sort?: string,
     *     order?: string,
     *     favorite?: bool,
     *     sessionIds?: array<string>
     * } $filters
     *
     * @return array{sessions: WidgetSession[], total: int}
     */
    public function findSessionsByWidget(
        string $widgetId,
        int $limit = 20,
        int $offset = 0,
        array $filters = [],
    ): array {
        $qb = $this->createQueryBuilder('ws')
            ->where('ws.widgetId = :widgetId')
            ->andWhere(self::NOT_A_TEST)
            ->setParameter('widgetId', $widgetId)
            ->setParameter('testPrefix', WidgetSession::TEST_PREFIX);

        $this->applyWidgetSessionListFilters($qb, $filters);

        $countQb = clone $qb;
        $total = (int) $countQb->select('COUNT(ws.id)')->getQuery()->getSingleScalarResult();

        // Apply sorting
        $sortField = match ($filters['sort'] ?? 'lastMessage') {
            'created' => 'ws.created',
            'messageCount' => 'ws.messageCount',
            'lastMessage' => 'ws.lastMessage',
            default => 'ws.lastMessage',
        };
        $sortOrder = ($filters['order'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';
        $qb->orderBy($sortField, $sortOrder);

        // Apply pagination
        $qb->setMaxResults($limit)
            ->setFirstResult($offset);

        $sessions = $qb->getQuery()->getResult();

        return [
            'sessions' => $sessions,
            'total' => $total,
        ];
    }

    /**
     * Find sessions waiting for human response for a widget.
     *
     * @return WidgetSession[]
     */
    public function findWaitingForHuman(string $widgetId): array
    {
        return $this->createQueryBuilder('ws')
            ->where('ws.widgetId = :widgetId')
            ->andWhere('ws.mode = :mode')
            ->andWhere(self::NOT_A_TEST)
            ->setParameter('widgetId', $widgetId)
            ->setParameter('mode', WidgetSession::MODE_WAITING)
            ->setParameter('testPrefix', WidgetSession::TEST_PREFIX)
            ->orderBy('ws.lastMessage', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Find all active human sessions for an operator.
     *
     * @return WidgetSession[]
     */
    public function findActiveHumanSessionsByOperator(int $operatorId): array
    {
        $now = time();

        return $this->createQueryBuilder('ws')
            ->where('ws.humanOperatorId = :operatorId')
            ->andWhere('ws.mode = :mode')
            ->andWhere('ws.expires > :now')
            ->setParameter('operatorId', $operatorId)
            ->setParameter('mode', WidgetSession::MODE_HUMAN)
            ->setParameter('now', $now)
            ->orderBy('ws.lastMessage', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Delete sessions by their session IDs.
     *
     * Returns the sessions that were found for deletion (caller must handle chat/message cleanup).
     *
     * @param string[] $sessionIds
     *
     * @return WidgetSession[] Sessions that were found
     */
    public function findBySessionIds(string $widgetId, array $sessionIds): array
    {
        if (empty($sessionIds)) {
            return [];
        }

        return $this->createQueryBuilder('ws')
            ->where('ws.widgetId = :widgetId')
            ->andWhere('ws.sessionId IN (:sessionIds)')
            ->setParameter('widgetId', $widgetId)
            ->setParameter('sessionIds', $sessionIds)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param array{
     *     status?: string,
     *     mode?: string,
     *     from?: int,
     *     to?: int,
     *     favorite?: bool,
     *     sessionIds?: array<string>
     * } $filters
     */
    private function applyWidgetSessionListFilters(QueryBuilder $qb, array $filters): void
    {
        if (isset($filters['status'])) {
            $now = time();
            if ('active' === $filters['status']) {
                $qb->andWhere('ws.expires > :now')
                    ->setParameter('now', $now);
            } elseif ('expired' === $filters['status']) {
                $qb->andWhere('ws.expires <= :now')
                    ->setParameter('now', $now);
            }
        }

        if (isset($filters['mode']) && in_array($filters['mode'], ['ai', 'human', 'waiting', 'internal'], true)) {
            $qb->andWhere('ws.mode = :mode')
                ->setParameter('mode', $filters['mode']);
        }

        if (isset($filters['from'])) {
            $qb->andWhere('ws.created >= :from')
                ->setParameter('from', $filters['from']);
        }
        if (isset($filters['to'])) {
            $qb->andWhere('ws.created <= :to')
                ->setParameter('to', $filters['to']);
        }

        if (isset($filters['favorite'])) {
            $qb->andWhere('ws.isFavorite = :isFavorite')
                ->setParameter('isFavorite', $filters['favorite']);
        }

        if (isset($filters['sessionIds']) && count($filters['sessionIds']) > 0) {
            $qb->andWhere('ws.sessionId IN (:sessionIds)')
                ->setParameter('sessionIds', $filters['sessionIds']);
        }
    }
}
