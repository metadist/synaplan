<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Run;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Run>
 */
class RunRepository extends ServiceEntityRepository
{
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
