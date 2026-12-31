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
    /** A settled call does not run any more, so its encrypted arguments go ({@see Approval::ARGS_SEALED}). */
    private const DROP_SEALED_ARGS = "BARGS = JSON_REMOVE(BARGS, '$.".Approval::ARGS_SEALED."')";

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

    /**
     * Stores how an approval ended, and nothing else of it. Its chat may have
     * been deleted while the call ran, and the row emptied with it: a flush
     * would write back what this object still holds of the arguments.
     *
     * @param bool $ofDeletedChat takes what was asked for off the row: the approval was asked for while the chat was being deleted, or the deletion was here already
     */
    public function saveOutcome(Approval $approval, bool $ofDeletedChat = false): void
    {
        $em = $this->getEntityManager();
        $statement = $em->getConnection()->prepare(
            'UPDATE BAPPROVALS SET BSTATUS = :status, BRESULTREF = :ref, BDECIDEDBY = :by, BDECIDEDAT = :at, '
            .($ofDeletedChat ? 'BARGS = NULL, BPREVIEW = NULL' : self::DROP_SEALED_ARGS).' WHERE BID = :id',
        );
        $statement->bindValue('status', $approval->getStatus());
        $statement->bindValue('ref', $approval->getResultRef());
        $statement->bindValue('by', $approval->getDecidedBy());
        $statement->bindValue('at', $approval->getDecidedAt());
        $statement->bindValue('id', $approval->getId());
        if ($statement->executeStatement() > 0 && $em->contains($approval)) {
            $em->refresh($approval);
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
     * The approvals of a Saved Task run that its owner decided or that ran out,
     * and whose step has not been taken further yet.
     *
     * @return list<Approval>
     */
    public function findAnsweredOfRun(int $runId): array
    {
        return $this->findOfRun($runId, [Approval::STATUS_APPROVED, Approval::STATUS_REJECTED, Approval::STATUS_EXPIRED]);
    }

    /**
     * The approvals of a Saved Task run whose step can still run.
     *
     * @return list<Approval>
     */
    public function findOpenOfRun(int $runId): array
    {
        return $this->findOfRun($runId, [Approval::STATUS_PENDING, Approval::STATUS_APPROVED]);
    }

    /**
     * Requests nobody answered yet although their Saved Task run has ended,
     * for example because the server restarted while it worked.
     *
     * @return list<Approval>
     */
    public function findPendingOfEndedRuns(int $limit = 100): array
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "SELECT a.BID FROM BAPPROVALS a
             JOIN BSAVEDTASK_RUNS r ON r.BID = CAST(SUBSTRING_INDEX(SUBSTRING(a.BREQUESTEDBY, 10), ':', 1) AS UNSIGNED)
             WHERE a.BSTATUS = :pending AND a.BREQUESTEDBY LIKE 'task_run:%' AND r.BSTATUS IN (:completed, :failed)
             ORDER BY a.BID ASC LIMIT ".$limit,
        );
        $statement->bindValue('pending', Approval::STATUS_PENDING);
        $statement->bindValue('completed', SavedTaskRun::STATUS_COMPLETED);
        $statement->bindValue('failed', SavedTaskRun::STATUS_FAILED);

        return $this->findBy(['id' => $statement->executeQuery()->fetchFirstColumn()], ['id' => 'ASC']);
    }

    /**
     * Compare-and-set: closes a request whose run has ended. One nobody
     * answered expires, one that was approved failed.
     */
    public function closeIfOpen(Approval $approval, string $reason): bool
    {
        $status = $approval->getStatus();
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BAPPROVALS SET BSTATUS = :closed, BRESULTREF = :reason, BDECIDEDAT = COALESCE(BDECIDEDAT, :now), '.self::DROP_SEALED_ARGS.' WHERE BID = :id AND BSTATUS = :open',
        );
        $statement->bindValue('closed', Approval::STATUS_PENDING === $status ? Approval::STATUS_EXPIRED : Approval::STATUS_FAILED);
        $statement->bindValue('reason', mb_strimwidth($reason, 0, Approval::RESULT_REF_LENGTH, '…'));
        $statement->bindValue('now', time());
        $statement->bindValue('id', $approval->getId());
        $statement->bindValue('open', $status);
        if (!$approval->isOpen() || 0 === $statement->executeStatement()) {
            return false;
        }
        $this->getEntityManager()->refresh($approval);

        return true;
    }

    /**
     * @param list<string> $statuses
     *
     * @return list<Approval>
     */
    private function findOfRun(int $runId, array $statuses): array
    {
        /** @var list<Approval> $rows */
        $rows = $this->createQueryBuilder('a')
            ->where('a.requestedBy LIKE :run')
            ->andWhere('a.status IN (:statuses)')
            ->setParameter('run', sprintf('task_run:%d:%%', $runId))
            ->setParameter('statuses', $statuses)
            ->orderBy('a.id', 'ASC')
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
            'UPDATE BAPPROVALS SET BSTATUS = :expired, BDECIDEDAT = :decidedAt, '.self::DROP_SEALED_ARGS.' WHERE BID = :id AND BSTATUS = :pending',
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

    /**
     * Drops the encrypted arguments of approved calls that never ran. The
     * rows stay approved.
     */
    public function forgetArgsOfUnusedApprovals(int $expiredBefore): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BAPPROVALS SET '.self::DROP_SEALED_ARGS." WHERE BSTATUS = :approved AND BEXPIRESAT < :before AND JSON_CONTAINS_PATH(BARGS, 'one', '$.".Approval::ARGS_SEALED."')",
        );
        $statement->bindValue('approved', Approval::STATUS_APPROVED);
        $statement->bindValue('before', $expiredBefore);
        $statement->executeStatement();
    }

    /**
     * The approvals of these requesters that are pending, or approved and not
     * run yet. Read first and closed one by one: a statement that changes them
     * by requester would lock every open approval there is.
     *
     * @return list<Approval>
     */
    public function findOpenForRequestedBy(string ...$requestedBy): array
    {
        return $this->findBy(['requestedBy' => array_values($requestedBy), 'status' => [Approval::STATUS_PENDING, Approval::STATUS_APPROVED]], ['id' => 'ASC']);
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
