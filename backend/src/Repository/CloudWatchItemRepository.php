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

    public function countSince(int $watchId, int $since): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.watchId = :watch')
            ->andWhere('i.created >= :since')
            ->andWhere('i.state != :skipped')
            ->setParameter('watch', $watchId)
            ->setParameter('since', $since)
            ->setParameter('skipped', CloudWatchItem::STATE_SKIPPED)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @param list<int> $watchIds */
    public function countForWatchesSince(array $watchIds, int $since): int
    {
        if ([] === $watchIds) {
            return 0;
        }

        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.watchId IN (:watches)')
            ->andWhere('i.created >= :since')
            ->andWhere('i.state != :skipped')
            ->setParameter('watches', $watchIds)
            ->setParameter('since', $since)
            ->setParameter('skipped', CloudWatchItem::STATE_SKIPPED)
            ->getQuery()
            ->getSingleScalarResult();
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
     * Files kept back by a limit since $cutoff or longer, oldest first.
     *
     * @return list<CloudWatchItem>
     */
    public function heldByLimit(int $cutoff): array
    {
        /** @var list<CloudWatchItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->innerJoin(CloudWatch::class, 'w', 'WITH', 'w.id = i.watchId')
            ->where('i.state = :waiting')
            ->andWhere('i.reason = :held')
            ->andWhere('i.updated <= :cutoff')
            ->andWhere('w.state = :active')
            ->setParameter('waiting', CloudWatchItem::STATE_WAITING)
            ->setParameter('held', CloudWatchItem::REASON_LIMIT_WAITING)
            ->setParameter('cutoff', $cutoff)
            ->setParameter('active', CloudWatch::STATE_ACTIVE)
            ->orderBy('i.id', 'ASC')
            ->setMaxResults(100)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /** How many files of the watch were handed on or finished since then. */
    public function countHandledSince(int $watchId, int $since): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.watchId = :watch')
            ->andWhere('i.updated >= :since')
            ->andWhere('i.state NOT IN (:open)')
            ->setParameter('watch', $watchId)
            ->setParameter('since', $since)
            ->setParameter('open', [CloudWatchItem::STATE_WAITING, CloudWatchItem::STATE_SKIPPED])
            ->getQuery()
            ->getSingleScalarResult();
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
