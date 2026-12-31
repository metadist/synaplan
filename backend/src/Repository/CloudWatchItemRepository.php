<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\File;
use App\Model\WatchTry;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CloudWatchItem>
 */
class CloudWatchItemRepository extends ServiceEntityRepository
{
    /** Longer than a request can take to receive and store a file. */
    private const RECEIVING_SECONDS = 3600;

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

    /**
     * The versions of the same file that came before this one and still wait.
     * One that came after it is newer, also when it is stored first.
     *
     * @return list<CloudWatchItem>
     */
    public function waitingBefore(CloudWatchItem $item): array
    {
        /** @var list<CloudWatchItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->where('i.watchId = :watch')
            ->andWhere('i.sourceId = :source')
            ->andWhere('i.state = :waiting')
            ->andWhere('i.id < :item')
            ->setParameter('watch', $item->getWatchId())
            ->setParameter('source', $item->getSourceId())
            ->setParameter('waiting', CloudWatchItem::STATE_WAITING)
            ->setParameter('item', $item->getId())
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Takes the row away, so the cloud may send this version again. Written
     * past the entities: after a database error they cannot be saved any more.
     */
    public function forget(CloudWatchItem $item): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM BCLOUDWATCHITEMS WHERE BID = ?', [$item->getId()]);
        $this->getEntityManager()->detach($item);
    }

    /**
     * The rows of these versions, each of its own file.
     *
     * @param list<int>             $watchIds
     * @param array<string, string> $versions cloud file id => version
     *
     * @return array<string, list<CloudWatchItem>> cloud file id => its rows
     */
    public function ofVersions(array $watchIds, array $versions): array
    {
        if ([] === $watchIds || [] === $versions) {
            return [];
        }
        /** @var list<CloudWatchItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->where('i.watchId IN (:watches)')
            ->andWhere('i.sourceId IN (:sources)')
            ->andWhere('i.version IN (:versions)')
            ->setParameter('watches', $watchIds)
            ->setParameter('sources', array_map(strval(...), array_keys($versions)))
            ->setParameter('versions', array_values(array_unique($versions)))
            ->getQuery()
            ->getResult();
        $of = [];
        foreach ($rows as $row) {
            if ($row->getVersion() === ($versions[$row->getSourceId()] ?? null)) {
                $of[$row->getSourceId()][] = $row;
            }
        }

        return $of;
    }

    /**
     * Files whose request died before they were stored. Their rows go, so the
     * cloud is told to send them again when it asks the next time.
     */
    public function forgetAbandoned(int $now): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE i FROM BCLOUDWATCHES w INNER JOIN BCLOUDWATCHITEMS i ON i.BWATCHID = w.BID WHERE i.BSTATE = ? AND i.BUPDATED <= ? AND i.BFILEID IS NULL',
            [CloudWatchItem::STATE_WAITING, $now - self::RECEIVING_SECONDS],
        );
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

    /**
     * Files that have settled since $cutoff, oldest first. One without a stored
     * file is still being received.
     *
     * @return list<CloudWatchItem>
     */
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
            ->andWhere('i.fileId IS NOT NULL')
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
     * Watches with files handed to the worker by $cutoff that nobody took, the
     * one with the oldest such file first.
     *
     * @return list<int>
     */
    public function watchesLostInQueue(int $cutoff): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('i')
            ->select('i.watchId')
            ->where('i.state = :queued')
            ->andWhere('i.updated <= :cutoff')
            ->setParameter('queued', CloudWatchItem::STATE_QUEUED)
            ->setParameter('cutoff', $cutoff)
            ->groupBy('i.watchId')
            ->orderBy('MIN(i.id)', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (int|string $id): int => (int) $id, $ids);
    }

    /**
     * Files of one watch handed to the worker that nobody took: the message
     * was lost. Oldest first.
     *
     * @return list<CloudWatchItem>
     */
    public function lostInQueue(int $watchId, int $cutoff, int $limit): array
    {
        /** @var list<CloudWatchItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->where('i.watchId = :watch')
            ->andWhere('i.state = :queued')
            ->andWhere('i.updated <= :cutoff')
            ->setParameter('watch', $watchId)
            ->setParameter('queued', CloudWatchItem::STATE_QUEUED)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('i.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Takes a queued file for this worker. Null when another worker has it, it
     * is finished, or it waits for another try than this one, so a message
     * that comes twice or late starts nothing twice and nothing too early.
     */
    public function take(int $itemId, int $now, int $attempt = 1): ?CloudWatchItem
    {
        $taken = (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BCLOUDWATCHITEMS SET BSTATE = :running, BUPDATED = :now WHERE BID = :id AND '.self::forTry($attempt),
            ['running' => CloudWatchItem::STATE_RUNNING, 'now' => $now, 'id' => $itemId] + self::tryParameters($attempt),
        );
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
     * is no longer with a worker. An interruption is remembered. Written past
     * the entities: after a database error they cannot be saved any more.
     */
    public function putBack(int $itemId, WatchTry $next): bool
    {
        return 1 === (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BCLOUDWATCHITEMS SET BSTATE = :queued, BUPDATED = GREATEST(BUPDATED + 1, :now), BREASON = IF(BREASON LIKE :interrupted, :again, :next) WHERE BID = :id AND BSTATE = :running',
            [
                'queued' => CloudWatchItem::STATE_QUEUED,
                'now' => time(),
                'interrupted' => WatchTry::INTERRUPTED.'%',
                'again' => (new WatchTry($next->number, true))->reason(),
                'next' => $next->reason(),
                'id' => $itemId,
                'running' => CloudWatchItem::STATE_RUNNING,
            ],
        );
    }

    /** The file waits for another one, so its place in the queue is not lost. */
    public function keepInQueue(int $itemId, int $attempt = 1): bool
    {
        return 1 === (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BCLOUDWATCHITEMS SET BUPDATED = GREATEST(BUPDATED + 1, :now) WHERE BID = :id AND '.self::forTry($attempt),
            ['now' => time(), 'id' => $itemId] + self::tryParameters($attempt),
        );
    }

    /** Queued, and for this try. The first try has no reason, or that its worker ended in the middle. */
    private static function forTry(int $attempt): string
    {
        return 'BSTATE = :queued AND (BREASON IN (:plain, :interrupted)'.(1 === $attempt ? ' OR BREASON IS NULL)' : ')');
    }

    /** @return array<string, string> */
    private static function tryParameters(int $attempt): array
    {
        return [
            'queued' => CloudWatchItem::STATE_QUEUED,
            'plain' => (new WatchTry($attempt))->reason() ?? WatchTry::INTERRUPTED,
            'interrupted' => (string) (new WatchTry($attempt, true))->reason(),
        ];
    }

    /**
     * Whether the cloud sent this version of a file before the other one, to
     * any of these watches. False when one of the two was never seen: then
     * nothing says which one is older.
     *
     * @param list<int> $watchIds
     */
    public function cameBefore(array $watchIds, string $sourceId, string $version, string $other): bool
    {
        if ([] === $watchIds || $version === $other) {
            return false;
        }
        $first = function (string $of) use ($watchIds, $sourceId): ?int {
            $id = $this->createQueryBuilder('i')
                ->select('MIN(i.id)')
                ->where('i.watchId IN (:watches)')
                ->andWhere('i.sourceId = :source')
                ->andWhere('i.version = :version')
                ->setParameter('watches', $watchIds)
                ->setParameter('source', $sourceId)
                ->setParameter('version', $of)
                ->getQuery()
                ->getSingleScalarResult();

            return null !== $id ? (int) $id : null;
        };
        $ours = $first($version);
        $theirs = null !== $ours ? $first($other) : null;

        return null !== $theirs && $ours < $theirs;
    }

    /**
     * The copies whose run is still to come end no earlier than $until, for as
     * long as their watch is there. Only those that end before $soon are
     * written, so a sweep does not touch every waiting file.
     */
    public function holdWorkingCopies(int $soon, int $until): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BFILES f INNER JOIN BCLOUDWATCHITEMS i ON i.BFILEID = f.BID INNER JOIN BCLOUDWATCHES w ON w.BID = i.BWATCHID'
            .' SET f.BEXPIRESAT = :until'
            .' WHERE w.BSTATE <> :stopped AND i.BSTATE IN (:open) AND f.BEPHEMERAL = 1 AND f.BEXPIRESAT < :soon',
            [
                'until' => $until,
                'stopped' => CloudWatch::STATE_STOPPED,
                'open' => [CloudWatchItem::STATE_WAITING, CloudWatchItem::STATE_QUEUED, CloudWatchItem::STATE_RUNNING],
                'soon' => $soon,
            ],
            ['open' => ArrayParameterType::STRING],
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
