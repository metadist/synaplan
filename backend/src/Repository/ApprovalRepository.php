<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Approval;
use App\Entity\SavedTaskRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Approval>
 */
class ApprovalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Approval::class);
    }

    public function save(Approval $approval, bool $flush = true): void
    {
        $this->getEntityManager()->persist($approval);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function findOneForOwner(int $id, int $ownerId): ?Approval
    {
        $row = $this->findOneBy(['id' => $id, 'ownerId' => $ownerId]);

        return $row instanceof Approval ? $row : null;
    }

    /**
     * @return list<Approval>
     */
    public function findForOwnerByStatus(int $ownerId, string $statusGroup, int $limit = 100): array
    {
        $qb = $this->createQueryBuilder('a')
            ->where('a.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->orderBy('a.created', 'DESC')
            ->setMaxResults($limit);

        if ('pending' === $statusGroup) {
            $qb->andWhere('a.status = :status')->setParameter('status', Approval::STATUS_PENDING);
        } else {
            $qb->andWhere('a.status IN (:statuses)')
                ->setParameter('statuses', [
                    Approval::STATUS_APPROVED,
                    Approval::STATUS_REJECTED,
                    Approval::STATUS_EXPIRED,
                    Approval::STATUS_EXECUTED,
                    Approval::STATUS_FAILED,
                ]);
        }

        return $qb->getQuery()->getResult();
    }

    public function countPendingForOwner(int $ownerId): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->where('a.ownerId = :ownerId')
            ->andWhere('a.status = :status')
            ->setParameter('ownerId', $ownerId)
            ->setParameter('status', Approval::STATUS_PENDING)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<Approval>
     */
    public function findExpiredPending(int $now, int $limit = 100): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.status = :status')
            ->andWhere('a.expiresAt < :now')
            ->setParameter('status', Approval::STATUS_PENDING)
            ->setParameter('now', $now)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Approvals rejected since $since whose Saved Task run still waits: the
     * owner answered while the run was working on its other steps, before it
     * was saved as waiting.
     *
     * @return list<Approval>
     */
    public function findRejectedWithWaitingRun(int $since, int $limit = 100): array
    {
        /** @var list<Approval> $rows */
        $rows = $this->createQueryBuilder('a')
            ->where('a.status = :rejected')
            ->andWhere('a.decidedAt >= :since')
            ->andWhere('EXISTS (SELECT r.id FROM '.SavedTaskRun::class." r WHERE r.status = :waiting AND a.requestedBy LIKE CONCAT('task_run:', r.id, ':%'))")
            ->setParameter('rejected', Approval::STATUS_REJECTED)
            ->setParameter('since', $since)
            ->setParameter('waiting', SavedTaskRun::STATUS_WAITING_APPROVAL)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<Approval>
     */
    public function findPending(int $limit = 500): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.status = :status')
            ->setParameter('status', Approval::STATUS_PENDING)
            ->orderBy('a.created', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Compare-and-set: only one of several concurrent sweeps can expire a
     * given approval, so its linked run is failed (and counted) once.
     */
    public function expireIfPending(int $id, int $decidedAt): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BAPPROVALS SET BSTATUS = :expired, BDECIDEDAT = :decidedAt WHERE BID = :id AND BSTATUS = :pending',
            [
                'expired' => Approval::STATUS_EXPIRED,
                'decidedAt' => $decidedAt,
                'id' => $id,
                'pending' => Approval::STATUS_PENDING,
            ]
        );

        return $affected > 0;
    }

    public function flush(): void
    {
        $this->getEntityManager()->flush();
    }

    /**
     * @param list<string> $statuses
     *
     * @return list<Approval>
     */
    public function findByToolAndStatuses(string $tool, array $statuses): array
    {
        if ([] === $statuses) {
            return [];
        }

        /** @var list<Approval> $rows */
        $rows = $this->createQueryBuilder('a')
            ->where('a.tool = :tool')
            ->andWhere('a.status IN (:statuses)')
            ->setParameter('tool', $tool)
            ->setParameter('statuses', $statuses)
            ->orderBy('a.created', 'DESC')
            ->setMaxResults(100)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * The newest approval of an owner that one requester asked for with one tool.
     */
    public function findLatestForOwnerRequest(int $ownerId, string $tool, string $requestedBy): ?Approval
    {
        $row = $this->createQueryBuilder('a')
            ->where('a.ownerId = :ownerId')
            ->andWhere('a.tool = :tool')
            ->andWhere('a.requestedBy = :requestedBy')
            ->setParameter('ownerId', $ownerId)
            ->setParameter('tool', $tool)
            ->setParameter('requestedBy', $requestedBy)
            ->orderBy('a.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row instanceof Approval ? $row : null;
    }

    /**
     * Compare-and-set: of several callers that redeem one approved row at the
     * same moment, exactly one gets it, and never after the row expired.
     */
    public function claimApproved(int $id, int $now): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BAPPROVALS SET BSTATUS = :executed WHERE BID = :id AND BSTATUS = :approved AND BEXPIRESAT >= :now',
        );
        $statement->bindValue('executed', Approval::STATUS_EXECUTED);
        $statement->bindValue('id', $id);
        $statement->bindValue('approved', Approval::STATUS_APPROVED);
        $statement->bindValue('now', $now);

        return $statement->executeStatement() > 0;
    }

    /**
     * Expires the approved rows of one kind of requester that nobody redeemed
     * before their lifetime ended, in one statement: a row a client redeems
     * at the same moment is no longer approved and stays as it is.
     *
     * @return int how many rows expired
     */
    public function expireApproved(string $requesterPrefix, int $now): int
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BAPPROVALS SET BSTATUS = :expired, BDECIDEDAT = :now
             WHERE BSTATUS = :approved AND BEXPIRESAT < :now AND BREQUESTEDBY LIKE :prefix',
        );
        $statement->bindValue('expired', Approval::STATUS_EXPIRED);
        $statement->bindValue('approved', Approval::STATUS_APPROVED);
        $statement->bindValue('now', $now);
        $statement->bindValue('prefix', addcslashes($requesterPrefix, '%_\\').'%');

        return $statement->executeStatement();
    }

    public function findLatestForRequestedBy(string $requestedBy): ?Approval
    {
        /** @var Approval|null $row */
        $row = $this->createQueryBuilder('a')
            ->where('a.requestedBy = :requestedBy')
            ->setParameter('requestedBy', $requestedBy)
            ->orderBy('a.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row;
    }

    public function deleteByOwner(int $ownerId): void
    {
        $this->createQueryBuilder('a')
            ->delete()
            ->where('a.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->getQuery()
            ->execute();
    }
}
