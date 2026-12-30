<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Approval;
use App\Entity\CloudWatchItem;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SavedTaskRun>
 */
class SavedTaskRunRepository extends ServiceEntityRepository
{
    public const RETAIN_MAX = 50;
    public const RETAIN_DAYS = 90;

    /** A run that lost its process: still running or queued since before the cutoff. */
    private const ABANDONED = '((BSTATUS = :running AND BSTARTED < :cutoff) OR (BSTATUS = :queued AND BCREATED < :cutoffTimestamp))';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SavedTaskRun::class);
    }

    /**
     * Newest first. Two runs of one second keep the order they were made in.
     *
     * @return list<SavedTaskRun>
     */
    public function findRecentForTask(int $savedTaskId, int $limit = 20, int $offset = 0): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.savedTaskId = :taskId')
            ->setParameter('taskId', $savedTaskId)
            ->orderBy('r.created', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The run of the task that ended last, by the time it ended. A run that
     * waits for an approval can end after one that was started later, so the
     * order the runs were made in does not say this.
     */
    public function findLastEndedForTask(int $savedTaskId): ?SavedTaskRun
    {
        return $this->createQueryBuilder('r')
            ->where('r.savedTaskId = :taskId')
            ->andWhere('r.status IN (:ended)')
            ->andWhere('r.finished IS NOT NULL')
            ->setParameter('taskId', $savedTaskId)
            ->setParameter('ended', [SavedTaskRun::STATUS_COMPLETED, SavedTaskRun::STATUS_FAILED])
            ->orderBy('r.finished', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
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

    /** Reads the run again, for a caller that may hold an older state of it. */
    public function reload(int $id): void
    {
        $run = $this->find($id);
        if ($run instanceof SavedTaskRun) {
            $this->getEntityManager()->refresh($run);
        }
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

    /**
     * The run a new file started since then, when no file is listed with it
     * yet. The files of one task run one after the other, so it is the run of
     * the file that was taken at that time.
     */
    public function startedByFileSince(int $savedTaskId, int $since): ?SavedTaskRun
    {
        $run = $this->createQueryBuilder('r')
            ->where('r.savedTaskId = :taskId')
            ->andWhere('r.trigger = :file')
            ->andWhere('r.created >= :since')
            ->andWhere('NOT EXISTS (SELECT i.id FROM '.CloudWatchItem::class.' i WHERE i.runId = r.id)')
            ->setParameter('taskId', $savedTaskId)
            ->setParameter('file', SavedTask::TRIGGER_FILE_EVENT)
            ->setParameter('since', $since)
            ->orderBy('r.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $run instanceof SavedTaskRun ? $run : null;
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
     *
     * @param list<int>|null $ownerIds only the runs of these owners' tasks; null for every abandoned run
     */
    public function failAbandoned(\DateTimeImmutable $cutoff, string $error, ?array $ownerIds = null): int
    {
        if ([] === $ownerIds) {
            return 0;
        }
        $sql = 'UPDATE BSAVEDTASK_RUNS SET BSTATUS = :failed, BERROR = :error, BFINISHED = :finished WHERE '.self::ABANDONED;
        $parameters = [
            'failed' => SavedTaskRun::STATUS_FAILED,
            'error' => $error,
            'finished' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ] + $this->abandonedBefore($cutoff);
        if (null === $ownerIds) {
            return (int) $this->getEntityManager()->getConnection()->executeStatement($sql, $parameters);
        }

        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            $sql.' AND BSAVEDTASKID IN (SELECT BID FROM BSAVEDTASKS WHERE BOWNERID IN (:owners))',
            $parameters + ['owners' => $ownerIds],
            ['owners' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * Whose runs {@see failAbandoned()} would end, so each owner can be told
     * in their own language.
     *
     * @return list<int>
     */
    public function ownersOfAbandoned(\DateTimeImmutable $cutoff): array
    {
        $owners = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT t.BOWNERID FROM BSAVEDTASK_RUNS r JOIN BSAVEDTASKS t ON t.BID = r.BSAVEDTASKID
             WHERE '.str_replace(['BSTATUS', 'BSTARTED', 'BCREATED'], ['r.BSTATUS', 'r.BSTARTED', 'r.BCREATED'], self::ABANDONED),
            $this->abandonedBefore($cutoff),
        );

        return array_map(intval(...), $owners);
    }

    /**
     * @return array<string, int|string>
     */
    private function abandonedBefore(\DateTimeImmutable $cutoff): array
    {
        return [
            'running' => SavedTaskRun::STATUS_RUNNING,
            'cutoff' => $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'queued' => SavedTaskRun::STATUS_QUEUED,
            'cutoffTimestamp' => $cutoff->getTimestamp(),
        ];
    }

    /**
     * Runs that still wait although an approval of theirs was decided or ran
     * out since $since: the answer came while the run was busy with its other
     * steps, or the worker that took it up was stopped.
     *
     * @return list<int>
     */
    public function findWaitingWithAnswer(int $since, int $limit = 100): array
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "SELECT DISTINCT r.BID FROM BAPPROVALS a
             JOIN BSAVEDTASK_RUNS r ON r.BID = CAST(SUBSTRING_INDEX(SUBSTRING(a.BREQUESTEDBY, 10), ':', 1) AS UNSIGNED)
             WHERE a.BSTATUS IN (:approved, :rejected, :expired) AND a.BDECIDEDAT >= :since
               AND a.BREQUESTEDBY LIKE 'task_run:%' AND r.BSTATUS = :waiting
             ORDER BY r.BID ASC LIMIT ".$limit,
        );
        $statement->bindValue('approved', Approval::STATUS_APPROVED);
        $statement->bindValue('rejected', Approval::STATUS_REJECTED);
        $statement->bindValue('expired', Approval::STATUS_EXPIRED);
        $statement->bindValue('since', $since);
        $statement->bindValue('waiting', SavedTaskRun::STATUS_WAITING_APPROVAL);

        return array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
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

    /**
     * What the change writes is stored together, or not at all when it throws.
     * Then the entity manager is closed: its entities hold values that were
     * never stored, so a caller that goes on would lose them silently.
     *
     * @template T
     *
     * @param \Closure(): T $change
     *
     * @return T
     */
    public function atOnce(\Closure $change): mixed
    {
        return $this->getEntityManager()->wrapInTransaction($change);
    }

    public function save(SavedTaskRun $run, bool $flush = true): void
    {
        $this->getEntityManager()->persist($run);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
