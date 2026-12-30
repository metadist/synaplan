<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CloudWatchItem>
 */
class CloudWatchItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CloudWatchItem::class);
    }

    public function findVersion(int $watchId, string $sourceId, string $version): ?CloudWatchItem
    {
        $item = $this->findOneBy([
            'watchId' => $watchId,
            'sourceId' => $sourceId,
            'version' => $version,
        ]);

        return $item instanceof CloudWatchItem ? $item : null;
    }

    /**
     * Files of these watches that were handed to the worker since then,
     * whatever became of them.
     *
     * @param list<int> $watchIds
     */
    public function countHandedOnSince(array $watchIds, int $since): int
    {
        return $this->countInHour($watchIds, $since, 'i.updated >= :since AND i.state NOT IN (:open)', ['open' => [CloudWatchItem::STATE_WAITING, CloudWatchItem::STATE_SKIPPED]]);
    }

    /**
     * The same, with the files that settle and are handed on next. A file held
     * back by a limit is in neither count.
     *
     * @param list<int> $watchIds
     */
    public function countTakenInSince(array $watchIds, int $since): int
    {
        return $this->countInHour(
            $watchIds,
            $since,
            '(i.updated >= :since AND i.state NOT IN (:open)) OR (i.state = :waiting AND i.reason IS NULL AND w.state = :active)',
            [
                'open' => [CloudWatchItem::STATE_WAITING, CloudWatchItem::STATE_SKIPPED],
                'waiting' => CloudWatchItem::STATE_WAITING,
                'active' => CloudWatch::STATE_ACTIVE,
            ],
        );
    }

    /**
     * @param list<int>                          $watchIds
     * @param array<string, string|list<string>> $parameters
     */
    private function countInHour(array $watchIds, int $since, string $which, array $parameters): int
    {
        if ([] === $watchIds) {
            return 0;
        }
        $query = $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->innerJoin(CloudWatch::class, 'w', 'WITH', 'w.id = i.watchId')
            ->where('i.watchId IN (:watches)')
            ->andWhere($which)
            ->setParameter('watches', $watchIds)
            ->setParameter('since', $since);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    /** @return list<CloudWatchItem> */
    public function waitingForSource(int $watchId, string $sourceId): array
    {
        /** @var list<CloudWatchItem> $rows */
        $rows = $this->findBy([
            'watchId' => $watchId,
            'sourceId' => $sourceId,
            'state' => CloudWatchItem::STATE_WAITING,
        ]);

        return $rows;
    }

    /** Files nobody has started on: for the person, one handed to the worker still waits. */
    public function countWaiting(int $watchId): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.watchId = :watch')
            ->andWhere('i.state IN (:waiting)')
            ->setParameter('watch', $watchId)
            ->setParameter('waiting', [CloudWatchItem::STATE_WAITING, CloudWatchItem::STATE_QUEUED])
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return list<CloudWatchItem> */
    public function due(int $cutoff): array
    {
        /** @var list<CloudWatchItem> $rows */
        // Files of a paused or stopped watch wait for it; left in, they would
        // fill every batch and no other watch's files would come through.
        $rows = $this->createQueryBuilder('i')
            ->innerJoin(CloudWatch::class, 'w', 'WITH', 'w.id = i.watchId')
            ->where('i.state = :waiting')
            ->andWhere('i.reason IS NULL')
            ->andWhere('i.updated <= :cutoff')
            ->andWhere('w.state = :active')
            ->setParameter('waiting', CloudWatchItem::STATE_WAITING)
            ->setParameter('cutoff', $cutoff)
            ->setParameter('active', CloudWatch::STATE_ACTIVE)
            // Oldest first: a sweep takes the files in the order they came,
            // so of two files that end in one second the one with the higher
            // id ended later, which is what lastAllFailed() reads.
            ->orderBy('i.id', 'ASC')
            ->setMaxResults(100)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Watches with files kept back by a limit since $cutoff or longer, the one
     * that waits longest first.
     *
     * @return list<int>
     */
    public function watchesHeldByLimit(int $cutoff): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('i')
            ->select('i.watchId')
            ->innerJoin(CloudWatch::class, 'w', 'WITH', 'w.id = i.watchId')
            ->where('i.state = :waiting')
            ->andWhere('i.reason = :held')
            ->andWhere('i.updated <= :cutoff')
            ->andWhere('w.state = :active')
            ->setParameter('waiting', CloudWatchItem::STATE_WAITING)
            ->setParameter('held', CloudWatchItem::REASON_LIMIT_WAITING)
            ->setParameter('cutoff', $cutoff)
            ->setParameter('active', CloudWatch::STATE_ACTIVE)
            ->groupBy('i.watchId')
            ->orderBy('MIN(i.id)', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (int|string $id): int => (int) $id, $ids);
    }

    /**
     * Files of one watch kept back by a limit since $cutoff or longer, oldest first.
     *
     * @return list<CloudWatchItem>
     */
    public function heldByLimit(int $watchId, int $cutoff, int $limit): array
    {
        /** @var list<CloudWatchItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->where('i.watchId = :watch')
            ->andWhere('i.state = :waiting')
            ->andWhere('i.reason = :held')
            ->andWhere('i.updated <= :cutoff')
            ->setParameter('watch', $watchId)
            ->setParameter('waiting', CloudWatchItem::STATE_WAITING)
            ->setParameter('held', CloudWatchItem::REASON_LIMIT_WAITING)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('i.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Files handed to the worker that nobody took: the message was lost.
     *
     * @return list<CloudWatchItem>
     */
    public function lostInQueue(int $cutoff): array
    {
        /** @var list<CloudWatchItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->where('i.state = :queued')
            ->andWhere('i.updated <= :cutoff')
            ->setParameter('queued', CloudWatchItem::STATE_QUEUED)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('i.id', 'ASC')
            ->setMaxResults(100)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Takes a queued file for this worker. Null when another worker has it or
     * it is finished, so a message that comes twice starts nothing twice.
     */
    public function take(int $itemId, int $now): ?CloudWatchItem
    {
        $taken = $this->getEntityManager()->createQuery(
            'UPDATE '.CloudWatchItem::class.' i SET i.state = :running, i.updated = :now WHERE i.id = :id AND i.state = :queued'
        )
            ->setParameter('running', CloudWatchItem::STATE_RUNNING)
            ->setParameter('now', $now)
            ->setParameter('id', $itemId)
            ->setParameter('queued', CloudWatchItem::STATE_QUEUED)
            ->execute();
        if (1 !== $taken) {
            return null;
        }
        $item = $this->find($itemId);
        if ($item instanceof CloudWatchItem) {
            $this->getEntityManager()->refresh($item);
        }

        return $item;
    }

    /**
     * Back into the queue after a try that did not end. False when the file
     * is no longer with a worker. Written past the entities: after a database
     * error they cannot be saved any more.
     */
    public function putBack(int $itemId, ?string $reason = null): bool
    {
        return $this->intoQueue($itemId, CloudWatchItem::STATE_RUNNING, $reason);
    }

    /** The file waits for another one, so its place in the queue is not lost. */
    public function keepInQueue(int $itemId): bool
    {
        return $this->intoQueue($itemId, CloudWatchItem::STATE_QUEUED, null);
    }

    private function intoQueue(int $itemId, string $from, ?string $reason): bool
    {
        return 1 === (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BCLOUDWATCHITEMS SET BSTATE = :queued, BUPDATED = GREATEST(BUPDATED + 1, :now), BREASON = COALESCE(:reason, BREASON) WHERE BID = :id AND BSTATE = :from',
            ['queued' => CloudWatchItem::STATE_QUEUED, 'now' => time(), 'reason' => $reason, 'id' => $itemId, 'from' => $from],
        );
    }

    /**
     * Whether the last $count files that reached the task of the watch all
     * failed. A file that is done in between starts the row anew; a file
     * that was skipped, still waits, or was not started because the task was
     * turned off is not part of it.
     */
    public function lastAllFailed(int $watchId, int $count): bool
    {
        $states = $this->createQueryBuilder('i')
            ->select('i.state')
            ->where('i.watchId = :watch')
            ->andWhere('(i.state = :done OR (i.state = :failed AND i.reason = :failedRun))')
            ->setParameter('watch', $watchId)
            ->setParameter('done', CloudWatchItem::STATE_DONE)
            ->setParameter('failed', CloudWatchItem::STATE_FAILED)
            ->setParameter('failedRun', CloudWatchItem::REASON_FAILED_RUN)
            ->orderBy('i.updated', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setMaxResults($count)
            ->getQuery()
            ->getSingleColumnResult();

        return count($states) === $count && !in_array(CloudWatchItem::STATE_DONE, $states, true);
    }

    /** @return list<CloudWatchItem> */
    public function stuckRunning(int $cutoff): array
    {
        /** @var list<CloudWatchItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->where('i.state = :running')
            ->andWhere('i.updated <= :cutoff')
            ->setParameter('running', CloudWatchItem::STATE_RUNNING)
            ->setParameter('cutoff', $cutoff)
            ->setMaxResults(200)
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
