<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Run;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Statement;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Run>
 */
class RunRepository extends ServiceEntityRepository
{
    /**
     * A chat run whose chat is gone. The highest chat is a value the caller
     * read before: read in here, a deletion would hold up every new chat until
     * it is committed. The chat is looked up run by run (`IS NULL`, not `NOT
     * EXISTS`): the other way the database may read the whole of `BCHATS`.
     */
    private const LEFTOVER = "BKIND = 'chat' AND BCHATID > 0 AND BCHATID < :highestChat AND BCREATED < :createdBefore"
        .' AND (SELECT c.BID FROM BCHATS c WHERE c.BID = BRUNS.BCHATID) IS NULL';

    /** Only when choosing: a chat that is gone gets no new message until the deletion. */
    private const NO_MESSAGES = ' AND (SELECT m.BID FROM BMESSAGES m WHERE m.BCHATID = BRUNS.BCHATID LIMIT 1) IS NULL';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Run::class);
    }

    public function findOneByUuid(string $uuid): ?Run
    {
        return $this->findOneBy(['uuid' => $uuid]);
    }

    public function save(Run $run): void
    {
        $this->getEntityManager()->persist($run);
        $this->getEntityManager()->flush();
    }

    /** One run, only when it belongs to $userId. */
    public function findOneForUser(string $uuid, int $userId): ?Run
    {
        return $this->findOneBy(['uuid' => $uuid, 'userId' => $userId]);
    }

    /**
     * The chat runs $userId started in one chat, newest first. A row without a
     * starter belongs to its owner.
     *
     * @return list<Run>
     */
    public function chatRunsStartedBy(int $userId, int $chatId, int $limit): array
    {
        /** @var list<Run> $runs */
        $runs = $this->startedBy($userId)
            ->andWhere('r.chatId = :chatId')
            ->setParameter('chatId', $chatId)
            ->orderBy('r.id', 'DESC')
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult();

        return $runs;
    }

    /**
     * The chats in which a chat run of $userId is in one of $statuses.
     *
     * @param list<string> $statuses
     *
     * @return list<array{chatId: int, status: string, waitReason: ?string}>
     */
    public function chatsWithChatRunsIn(int $userId, array $statuses): array
    {
        /** @var list<array{chatId: int|string|null, status: string, waitReason: ?string}> $rows */
        $rows = $this->startedBy($userId)
            ->select('r.chatId AS chatId', 'r.status AS status', 'r.waitReason AS waitReason')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('r.chatId IS NOT NULL')
            ->setParameter('statuses', $statuses)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => ['chatId' => (int) $row['chatId'], 'status' => $row['status'], 'waitReason' => $row['waitReason']], $rows);
    }

    /**
     * The chat runs of these people in one chat that have not ended.
     *
     * @param list<int> $userIds
     *
     * @return list<array{uuid: string, userId: int, status: string, waitReason: ?string}>
     */
    public function openChatRunsIn(int $chatId, array $userIds): array
    {
        /** @var list<array{uuid: string, userId: int, status: string, waitReason: ?string}> $rows */
        $rows = $this->createQueryBuilder('r')
            ->select('r.uuid AS uuid', 'r.userId AS userId', 'r.status AS status', 'r.waitReason AS waitReason')
            ->where('r.userId IN (:userIds)')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('r.chatId = :chatId')
            ->andWhere('r.kind = :kind')
            ->setParameter('userIds', $userIds)
            ->setParameter('statuses', [Run::STATUS_QUEUED, Run::STATUS_RUNNING, Run::STATUS_WAITING])
            ->setParameter('chatId', $chatId)
            ->setParameter('kind', Run::KIND_CHAT)
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    private function startedBy(int $userId): QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->where('r.kind = :kind')
            ->andWhere('r.startedBy = :userId OR (r.startedBy IS NULL AND r.userId = :userId)')
            ->setParameter('kind', Run::KIND_CHAT)
            ->setParameter('userId', $userId);
    }

    /**
     * @return list<string>
     */
    public function uuidsForUser(int $userId): array
    {
        /** @var list<array{uuid: string}> $rows */
        $rows = $this->createQueryBuilder('r')
            ->select('r.uuid')
            ->where('r.userId = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): string => $row['uuid'], $rows);
    }

    public function deleteForUser(int $userId): int
    {
        return (int) $this->createQueryBuilder('r')
            ->delete()
            ->where('r.userId = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute();
    }

    /**
     * @param list<int> $chatIds
     *
     * @return list<string> the chat runs of these chats, whoever asked for them
     */
    public function uuidsOfChats(array $chatIds): array
    {
        if ([] === $chatIds) {
            return [];
        }

        /** @var list<string> $uuids */
        $uuids = $this->createQueryBuilder('r')
            ->select('r.uuid')
            ->where('r.chatId IN (:chatIds)')
            ->andWhere('r.kind = :kind')
            ->setParameter('chatIds', $chatIds)
            ->setParameter('kind', Run::KIND_CHAT)
            ->getQuery()
            ->getSingleColumnResult();

        return $uuids;
    }

    /** @return list<string> the chat runs of one chat, whoever asked for them */
    public function uuidsOfChat(int $chatId): array
    {
        /** @var list<string> $uuids */
        $uuids = $this->createQueryBuilder('r')
            ->select('r.uuid')
            ->where('r.chatId = :chatId')
            ->andWhere('r.kind = :kind')
            ->setParameter('chatId', $chatId)
            ->setParameter('kind', Run::KIND_CHAT)
            ->getQuery()
            ->getSingleColumnResult();

        return $uuids;
    }

    /**
     * By their unique id: `BCHATID` has no index, so a deletion by chat would
     * lock the rows of everybody's runs.
     *
     * @param list<string> $uuids
     */
    public function deleteByUuids(array $uuids): int
    {
        return (int) $this->createQueryBuilder('r')
            ->delete()
            ->where('r.uuid IN (:uuids)')
            ->setParameter('uuids', $uuids)
            ->getQuery()
            ->execute();
    }

    /** Whether the tables that decide what a leftover is were all made at least $seconds ago; false when the database does not say. */
    public function tablesAreOlderThan(int $seconds): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME IN ('BCHATS', 'BMESSAGES', 'BRUNS') AND CREATE_TIME <= NOW() - INTERVAL :seconds SECOND",
        );
        $statement->bindValue('seconds', $seconds, ParameterType::INTEGER);

        return 3 === (int) $statement->executeQuery()->fetchOne();
    }

    /** How many runs {@see self::leftovers()} would find without a limit. */
    public function countLeftovers(int $highestChat, int $createdBefore): int
    {
        $statement = $this->leftoverStatement('SELECT COUNT(*) FROM BRUNS WHERE '.self::LEFTOVER.self::NO_MESSAGES, $highestChat, $createdBefore);

        return (int) $statement->executeQuery()->fetchOne();
    }

    /**
     * Chat runs created before $createdBefore whose chat is gone, oldest first.
     *
     * @return array<int, string> their UUID by row id
     */
    public function leftovers(int $highestChat, int $createdBefore, int $afterId, int $limit): array
    {
        $statement = $this->leftoverStatement(
            'SELECT BID, BUUID FROM BRUNS WHERE BID > :afterId AND '.self::LEFTOVER.self::NO_MESSAGES.' ORDER BY BID LIMIT '.max(1, $limit),
            $highestChat,
            $createdBefore,
        );
        $statement->bindValue('afterId', $afterId, ParameterType::INTEGER);

        /** @var array<int, string> $found */
        $found = $statement->executeQuery()->fetchAllKeyValue();

        return $found;
    }

    /**
     * Deletes those of $ids that are leftovers now. The conditions are asked
     * again here, so a run of an existing chat stays whatever id is passed.
     *
     * @param list<int> $ids
     *
     * @return list<string> the UUIDs of the rows this deleted
     */
    public function deleteLeftovers(array $ids, int $highestChat, int $createdBefore): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<string> $gone */
        $gone = $this->getEntityManager()->getConnection()->executeQuery(
            'DELETE FROM BRUNS WHERE BID IN (:ids) AND '.self::LEFTOVER.' RETURNING BUUID',
            ['ids' => $ids, 'highestChat' => $highestChat, 'createdBefore' => $createdBefore],
            ['ids' => ArrayParameterType::INTEGER, 'highestChat' => ParameterType::INTEGER, 'createdBefore' => ParameterType::INTEGER],
        )->fetchFirstColumn();

        return $gone;
    }

    private function leftoverStatement(string $sql, int $highestChat, int $createdBefore): Statement
    {
        $statement = $this->getEntityManager()->getConnection()->prepare($sql);
        $statement->bindValue('highestChat', $highestChat, ParameterType::INTEGER);
        $statement->bindValue('createdBefore', $createdBefore, ParameterType::INTEGER);

        return $statement;
    }

    /** Runs in other accounts that $userId started keep running, without the starter's id. */
    public function clearStartedBy(int $userId): int
    {
        return (int) $this->createQueryBuilder('r')
            ->update()
            ->set('r.startedBy', ':none')
            ->where('r.startedBy = :userId')
            ->setParameter('none', null)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute();
    }
}
