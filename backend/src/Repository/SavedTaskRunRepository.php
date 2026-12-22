<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SavedTaskRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SavedTaskRun>
 */
class SavedTaskRunRepository extends ServiceEntityRepository
{
    public const RETAIN_MAX = 50;
    public const RETAIN_DAYS = 90;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SavedTaskRun::class);
    }

    /**
     * @return list<SavedTaskRun>
     */
    public function findRecentForTask(int $savedTaskId, int $limit = 20, int $offset = 0): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.savedTaskId = :taskId')
            ->setParameter('taskId', $savedTaskId)
            ->orderBy('r.created', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countForTask(int $savedTaskId): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.savedTaskId = :taskId')
            ->setParameter('taskId', $savedTaskId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<SavedTaskRun>
     */
    public function findWaitingForTask(int $savedTaskId): array
    {
        /** @var list<SavedTaskRun> $runs */
        $runs = $this->createQueryBuilder('r')
            ->where('r.savedTaskId = :taskId')
            ->andWhere('r.status = :status')
            ->setParameter('taskId', $savedTaskId)
            ->setParameter('status', SavedTaskRun::STATUS_WAITING_APPROVAL)
            ->getQuery()
            ->getResult();

        return $runs;
    }

    public function hasActiveRunForTask(int $savedTaskId): bool
    {
        $count = (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.savedTaskId = :taskId')
            ->andWhere('r.status IN (:statuses)')
            ->setParameter('taskId', $savedTaskId)
            ->setParameter('statuses', [SavedTaskRun::STATUS_QUEUED, SavedTaskRun::STATUS_RUNNING])
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * A run still queued or running since before $cutoff has lost the process
     * that owned it (restart, crash, kill); it gets a terminal state instead
     * of showing "running" forever.
     */
    public function failAbandoned(\DateTimeImmutable $cutoff, string $error): int
    {
        $utc = new \DateTimeZone('UTC');

        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BSAVEDTASK_RUNS SET BSTATUS = :failed, BERROR = :error, BFINISHED = :finished
             WHERE (BSTATUS = :running AND BSTARTED < :cutoff) OR (BSTATUS = :queued AND BCREATED < :cutoffTimestamp)',
            [
                'failed' => SavedTaskRun::STATUS_FAILED,
                'error' => $error,
                'finished' => (new \DateTimeImmutable('now', $utc))->format('Y-m-d H:i:s'),
                'running' => SavedTaskRun::STATUS_RUNNING,
                'cutoff' => $cutoff->setTimezone($utc)->format('Y-m-d H:i:s'),
                'queued' => SavedTaskRun::STATUS_QUEUED,
                'cutoffTimestamp' => $cutoff->getTimestamp(),
            ]
        );
    }

    /**
     * Compare-and-set: a second click, or a sweep next to the request, finds
     * the waiting run already ended, so it is ended (and counted) once.
     */
    public function failIfWaiting(int $id): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BSAVEDTASK_RUNS SET BSTATUS = :failed WHERE BID = :id AND BSTATUS = :waiting',
            [
                'failed' => SavedTaskRun::STATUS_FAILED,
                'id' => $id,
                'waiting' => SavedTaskRun::STATUS_WAITING_APPROVAL,
            ]
        );

        return $affected > 0;
    }

    public function deleteForTask(int $savedTaskId): void
    {
        $this->createQueryBuilder('r')
            ->delete()
            ->where('r.savedTaskId = :taskId')
            ->setParameter('taskId', $savedTaskId)
            ->getQuery()
            ->execute();
    }

    public function prune(int $savedTaskId, \DateTimeImmutable $now): void
    {
        $cutoff = $now->modify('-'.self::RETAIN_DAYS.' days')->getTimestamp();
        $this->createQueryBuilder('r')
            ->delete()
            ->where('r.savedTaskId = :taskId')
            ->andWhere('r.created < :cutoff')
            ->setParameter('taskId', $savedTaskId)
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->execute();

        $keep = $this->findRecentForTask($savedTaskId, self::RETAIN_MAX);
        if (count($keep) < self::RETAIN_MAX) {
            return;
        }
        $oldestKept = $keep[array_key_last($keep)]->getCreated();
        $this->createQueryBuilder('r')
            ->delete()
            ->where('r.savedTaskId = :taskId')
            ->andWhere('r.created < :oldest')
            ->setParameter('taskId', $savedTaskId)
            ->setParameter('oldest', $oldestKept)
            ->getQuery()
            ->execute();
    }

    public function save(SavedTaskRun $run, bool $flush = true): void
    {
        $this->getEntityManager()->persist($run);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
