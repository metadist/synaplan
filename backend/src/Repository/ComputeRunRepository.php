<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Approval;
use App\Entity\ComputeRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ComputeRun>
 */
class ComputeRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ComputeRun::class);
    }

    public function save(ComputeRun $run): void
    {
        $this->getEntityManager()->persist($run);
        $this->getEntityManager()->flush();
    }

    public function deleteByUser(int $userId): void
    {
        $this->createQueryBuilder('r')
            ->delete()
            ->where('r.userId = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute();
    }

    public function findOneByRunId(string $runId): ?ComputeRun
    {
        $found = $this->findOneBy(['runId' => $runId]);

        return $found instanceof ComputeRun ? $found : null;
    }

    public function findQueuedByApproval(int $approvalId): ?ComputeRun
    {
        $found = $this->findOneBy([
            'approvalId' => $approvalId,
            'status' => ComputeRun::STATUS_QUEUED,
        ]);

        return $found instanceof ComputeRun ? $found : null;
    }

    /**
     * The scripts of one caller that the sandbox is running right now for
     * one of these messages.
     *
     * @param list<int> $messageIds
     *
     * @return list<ComputeRun>
     */
    public function findRunningOfMessages(int $userId, string $invokedVia, array $messageIds): array
    {
        if ([] === $messageIds) {
            return [];
        }

        /** @var list<ComputeRun> $found */
        $found = $this->createQueryBuilder('r')
            ->where('r.userId = :userId')
            ->andWhere('r.invokedVia = :via')
            ->andWhere('r.status = :running')
            ->andWhere('r.messageId IN (:messages)')
            ->setParameter('userId', $userId)
            ->setParameter('via', $invokedVia)
            ->setParameter('running', ComputeRun::STATUS_RUNNING)
            ->setParameter('messages', $messageIds)
            ->getQuery()
            ->getResult();

        return $found;
    }

    /**
     * Runs of one caller that hold a sidecar slot. A queued row tied to an
     * approval holds one only once the approval was given: before that the
     * run cannot start, and after a refusal it never will.
     */
    public function countActiveForUser(int $userId): int
    {
        $given = $this->getEntityManager()->createQueryBuilder()
            ->select('a.id')
            ->from(Approval::class, 'a')
            ->where('a.id = r.approvalId')
            ->andWhere('a.status = :approved');

        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.userId = :userId')
            ->andWhere('r.status = :running OR (r.status = :queued AND (r.approvalId IS NULL OR EXISTS ('.$given->getDQL().')))')
            ->setParameter('userId', $userId)
            ->setParameter('running', ComputeRun::STATUS_RUNNING)
            ->setParameter('queued', ComputeRun::STATUS_QUEUED)
            ->setParameter('approved', Approval::STATUS_APPROVED)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function sumDurationMsSince(int $userId, \DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COALESCE(SUM(r.durationMs), 0)')
            ->where('r.userId = :userId')
            ->andWhere('r.created >= :since')
            ->setParameter('userId', $userId)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countSince(\DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.created >= :since')
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countFailedSince(\DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.created >= :since')
            ->andWhere('r.status IN (:failed)')
            ->setParameter('since', $since)
            ->setParameter('failed', [ComputeRun::STATUS_FAILED, ComputeRun::STATUS_CANCELLED])
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<ComputeRun>
     */
    public function findStaleOpenRuns(\DateTimeImmutable $before): array
    {
        /* @var list<ComputeRun> */
        return $this->createQueryBuilder('r')
            ->where('r.status IN (:open)')
            ->andWhere('r.created < :before')
            ->setParameter('open', [ComputeRun::STATUS_QUEUED, ComputeRun::STATUS_RUNNING])
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();
    }

    /**
     * Finished runs whose end lies in [$from, $before).
     *
     * @return list<ComputeRun>
     */
    public function findFinalRunsBetween(\DateTimeImmutable $from, \DateTimeImmutable $before): array
    {
        /* @var list<ComputeRun> */
        return $this->createQueryBuilder('r')
            ->where('r.status IN (:final)')
            ->andWhere('COALESCE(r.finished, r.created) >= :from')
            ->andWhere('COALESCE(r.finished, r.created) < :before')
            ->setParameter('final', [ComputeRun::STATUS_SUCCEEDED, ComputeRun::STATUS_FAILED, ComputeRun::STATUS_CANCELLED])
            ->setParameter('from', $from)
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();
    }
}
