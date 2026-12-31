<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Model\ProjectItemPlace;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Every read of project items filters on the project and on visibility: a
 * `private` item is seen only by the member who made it.
 *
 * @extends ServiceEntityRepository<ProjectItem>
 */
final class ProjectItemRepository extends ServiceEntityRepository
{
    /**
     * The half of the list an item stands in. Still ahead is what waits for
     * a yes or no, a task that is not done, and a date that is not over or
     * repeats; a date without a time is not.
     */
    private const HALF = 'CASE WHEN i.state = :proposed OR i.proposedChange IS NOT NULL'
        .' OR (i.kind = :task AND i.state = :open)'
        .' OR (i.kind = :date AND (i.rrule IS NOT NULL OR COALESCE(i.endAt, i.startAt) >= :over))'
        .' THEN 0 ELSE 1 END';

    /** As much of a detail as says whether it starts with a currency: the three letters and " · ". */
    private const DETAIL_START = 6;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProjectItem::class);
    }

    public function findVisible(int $projectId, string $uuid, int $viewerId): ?ProjectItem
    {
        $item = $this->visible($projectId, $viewerId)
            ->andWhere('i.uuid = :uuid')
            ->setParameter('uuid', $uuid)
            ->getQuery()
            ->getOneOrNullResult();

        return $item instanceof ProjectItem ? $item : null;
    }

    /**
     * Ordered for the board: the plan order first, then by time (a date's
     * start, a task's due time), then the oldest first.
     *
     * @return list<ProjectItem>
     */
    public function listVisible(int $projectId, int $viewerId, ?string $kind, ?string $state, bool $waitingOnly): array
    {
        /** @var list<ProjectItem> $rows */
        $rows = $this->inBoardOrder($this->asked($projectId, $viewerId, $kind, $state, $waitingOnly))->getQuery()->getResult();

        return $rows;
    }

    /**
     * Where the next items of the list stand that a person sees: what is
     * still ahead first, then the rest, each half the newest first.
     *
     * @param \DateTimeImmutable    $over  a date that ended before it is over everywhere
     * @param ProjectItemPlace|null $after the last place that was read; null from the start
     *
     * @return list<ProjectItemPlace>
     */
    public function placesVisible(int $projectId, int $viewerId, ?string $kind, ?string $state, bool $waitingOnly, \DateTimeImmutable $over, ?ProjectItemPlace $after, int $limit): array
    {
        $query = $this->asked($projectId, $viewerId, $kind, $state, $waitingOnly)
            ->select('i.id AS id', self::HALF.' AS half')
            ->setParameter('proposed', ProjectItem::STATE_PROPOSED)
            ->setParameter('task', ProjectItem::KIND_TASK)
            ->setParameter('open', ProjectItem::STATE_OPEN)
            ->setParameter('date', ProjectItem::KIND_DATE)
            ->setParameter('over', $over)
            ->orderBy('half', 'ASC')
            ->addOrderBy('i.id', 'DESC')
            ->setMaxResults($limit);
        if (null !== $after) {
            $query->andWhere(\sprintf('%1$s > :half OR (%1$s = :half AND i.id < :last)', self::HALF))
                ->setParameter('half', $after->half)
                ->setParameter('last', $after->id);
        }

        /** @var list<array{id: int|string, half: int|string}> $rows */
        $rows = $query->getQuery()->getArrayResult();

        return array_map(static fn (array $row): ProjectItemPlace => new ProjectItemPlace((int) $row['half'], (int) $row['id']), $rows);
    }

    /**
     * The newest items in these states a person sees, the newest first, cut
     * in the database: what a model is shown of the board.
     *
     * @param list<string> $states
     *
     * @return list<ProjectItem>
     */
    public function latestVisible(int $projectId, int $viewerId, array $states, int $limit): array
    {
        /** @var list<ProjectItem> $rows */
        $rows = $this->visible($projectId, $viewerId)
            ->andWhere('i.state IN (:states)')
            ->setParameter('states', $states)
            ->orderBy('i.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * What an answer in a project chat is told of the board: the open
     * items in board order, then the done ones, the latest first. Both are
     * cut in the database. Proposals, dropped items and notes are left out.
     *
     * @return list<ProjectItem>
     */
    public function confirmedForAnswer(int $projectId, int $viewerId, int $limit): array
    {
        /** @var list<ProjectItem> $open */
        $open = $this->inBoardOrder($this->confirmed($projectId, $viewerId, [ProjectItem::STATE_OPEN]))
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
        if (\count($open) >= $limit) {
            return $open;
        }

        /** @var list<ProjectItem> $done */
        $done = $this->confirmed($projectId, $viewerId, [ProjectItem::STATE_DONE])
            ->orderBy('i.updated', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setMaxResults($limit - \count($open))
            ->getQuery()
            ->getResult();

        return [...$open, ...$done];
    }

    /** How many items {@see confirmedForAnswer()} would return without its limit. */
    public function countConfirmedForAnswer(int $projectId, int $viewerId): int
    {
        return (int) $this->confirmed($projectId, $viewerId, [ProjectItem::STATE_OPEN, ProjectItem::STATE_DONE])
            ->select('COUNT(i.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The confirmed notes an answer in a project chat is told of, all of
     * them, the newest first: how many go along is decided by the answering
     * model's context window.
     *
     * @return list<ProjectItem>
     */
    public function notesForAnswer(int $projectId, int $viewerId): array
    {
        /** @var list<ProjectItem> $rows */
        $rows = $this->notes($projectId, $viewerId)
            ->orderBy('i.updated', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Reads the items under a lock, as they are now. A transaction that
     * changes items locks them all before it reads anything else: MariaDB
     * refuses to lock or change a row that changed after the transaction
     * first read something, and the whole transaction is lost.
     *
     * @param list<int> $ids
     *
     * @return array<int, ProjectItem> by id; one that is gone or in another project is missing
     */
    public function lockInProject(int $projectId, array $ids): array
    {
        $byId = [];
        foreach ($this->lock($projectId, 'i.id', $ids) as $item) {
            $byId[(int) $item->getId()] = $item;
        }

        return $byId;
    }

    /**
     * The items under these, locked like {@see self::lockInProject()}.
     *
     * @param list<int> $parentIds
     *
     * @return list<ProjectItem>
     */
    public function lockChildren(int $projectId, array $parentIds): array
    {
        return $this->lock($projectId, 'i.parentId', $parentIds);
    }

    /**
     * @param list<int> $ids
     *
     * @return list<ProjectItem> the oldest first
     */
    private function lock(int $projectId, string $field, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        /** @var list<ProjectItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->where('i.projectId = :project')
            ->andWhere($field.' IN (:ids)')
            ->setParameter('project', $projectId)
            ->setParameter('ids', $ids)
            ->orderBy('i.id', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $rows;
    }

    /**
     * @param list<string> $states
     *
     * @return list<string> the titles of the items of one kind in these states the viewer sees
     */
    public function titlesOfKind(int $projectId, int $viewerId, string $kind, array $states): array
    {
        /** @var list<string> $titles */
        $titles = $this->visible($projectId, $viewerId)
            ->select('i.title')
            ->andWhere('i.kind = :kind')
            ->andWhere('i.state IN (:states)')
            ->setParameter('kind', $kind)
            ->setParameter('states', $states)
            ->getQuery()
            ->getSingleColumnResult();

        return $titles;
    }

    /**
     * The titles of one kind that were turned down, of what the viewer sees. An item that left the
     * board because the answer that wrote it was undone is not one of them:
     * its newest log row is that undo, and nobody said no to it.
     *
     * @return list<string>
     */
    public function turnedDownTitlesOfKind(int $projectId, int $viewerId, string $kind): array
    {
        /** @var list<string> $titles */
        $titles = $this->visible($projectId, $viewerId)
            ->select('i.title')
            ->andWhere('i.kind = :kind')
            ->andWhere('i.state = :dropped')
            ->andWhere('NOT EXISTS (SELECT l.id FROM '.ProjectItemLog::class.' l WHERE l.itemId = i.id AND l.action = :undone'
                .' AND l.id = (SELECT MAX(m.id) FROM '.ProjectItemLog::class.' m WHERE m.itemId = i.id))')
            ->setParameter('kind', $kind)
            ->setParameter('dropped', ProjectItem::STATE_DROPPED)
            ->setParameter('undone', ProjectItemLog::ACTION_UNDONE)
            ->getQuery()
            ->getSingleColumnResult();

        return $titles;
    }

    /**
     * What tells two items of one kind apart, for every item the viewer sees
     * in any state. Plain columns, never the texts: a project may hold
     * thousands. Of the detail only its start (`mark`), where a cost in
     * another currency than the project's names it.
     *
     * @return list<array{title: string, amount: string|null, startAt: \DateTimeImmutable|null, endAt: \DateTimeImmutable|null, mark: string|null}>
     */
    public function factsOfKind(int $projectId, int $viewerId, string $kind): array
    {
        /** @var list<array{title: string, amount: string|null, startAt: \DateTimeImmutable|null, endAt: \DateTimeImmutable|null, mark: string|null}> $rows */
        $rows = $this->visible($projectId, $viewerId)
            ->select('i.title, i.amount, i.startAt, i.endAt, SUBSTRING(i.detail, 1, '.self::DETAIL_START.') AS mark')
            ->andWhere('i.kind = :kind')
            ->setParameter('kind', $kind)
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    /**
     * How many items count towards what a project may hold. An item that was
     * removed or turned down does not: removing one makes room.
     */
    public function countOnBoard(int $projectId): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.projectId = :project')
            ->andWhere('i.state <> :dropped')
            ->setParameter('project', $projectId)
            ->setParameter('dropped', ProjectItem::STATE_DROPPED)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Every item the project ever had, the removed ones too. */
    public function countInProject(int $projectId): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.projectId = :project')
            ->setParameter('project', $projectId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, string> id => uuid, only for items of this project the viewer may see
     */
    public function uuidsByIds(int $projectId, array $ids, int $viewerId): array
    {
        if ([] === $ids) {
            return [];
        }
        /** @var list<array{id: int|string, uuid: string}> $rows */
        $rows = $this->visible($projectId, $viewerId)
            ->select('i.id, i.uuid')
            ->andWhere('i.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['id']] = $row['uuid'];
        }

        return $map;
    }

    /**
     * @return list<ProjectItem> what everybody sees and a proposed change waits on, as it is stored now
     */
    public function sharedWithQuestion(int $projectId): array
    {
        /** @var list<ProjectItem> $rows */
        $rows = $this->visible($projectId, 0)
            ->andWhere('i.proposedChange IS NOT NULL')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $rows;
    }

    /**
     * @param list<string> $uuids
     *
     * @return list<string> those of the items that everybody in the project sees
     */
    public function sharedAmong(int $projectId, array $uuids): array
    {
        if ([] === $uuids) {
            return [];
        }
        /** @var list<string> $shared */
        $shared = $this->visible($projectId, 0)
            ->select('i.uuid')
            ->andWhere('i.uuid IN (:uuids)')
            ->setParameter('uuids', $uuids)
            ->getQuery()
            ->getSingleColumnResult();

        return $shared;
    }

    /**
     * Removes the items of a project and their log, for deleting the project
     * or the account that owns it.
     */
    public function deleteByProject(int $projectId): void
    {
        $connection = $this->getEntityManager()->getConnection();
        foreach (['BPROJECTITEMLOG', 'BPROJECTITEMS'] as $table) {
            $statement = $connection->prepare('DELETE FROM '.$table.' WHERE BPROJECTID = :project');
            $statement->bindValue('project', $projectId);
            $statement->executeStatement();
        }
    }

    /**
     * @param list<int> $ids
     *
     * @return list<ProjectItem> those of the ids the viewer may see, in board order
     */
    public function visibleByIds(int $projectId, int $viewerId, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        /** @var list<ProjectItem> $rows */
        $rows = $this->inBoardOrder($this->visible($projectId, $viewerId)->andWhere('i.id IN (:ids)')->setParameter('ids', $ids))
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Locked like {@see self::lockInProject()}.
     *
     * @param list<string> $uuids
     *
     * @return list<ProjectItem> those of the items the viewer may see, the oldest first
     */
    public function lockVisibleByUuids(int $projectId, int $viewerId, array $uuids): array
    {
        if ([] === $uuids) {
            return [];
        }
        /** @var list<ProjectItem> $rows */
        $rows = $this->visible($projectId, $viewerId)
            ->andWhere('i.uuid IN (:uuids)')
            ->setParameter('uuids', $uuids)
            ->orderBy('i.id', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $rows;
    }

    /**
     * The dates the events of a calendar file may stand for: those that came
     * with one of these UIDs, have one of these ids, or start at one of
     * these moments. In any state, locked like {@see self::lockInProject()}.
     *
     * @param list<string>             $uids   hashed as they are stored
     * @param list<string>             $uuids
     * @param list<\DateTimeImmutable> $starts
     *
     * @return list<ProjectItem> those the viewer may see, the oldest first
     */
    public function lockDatesOfEvents(int $projectId, int $viewerId, array $uids, array $uuids, array $starts): array
    {
        if ([] === $uids) {
            return [];
        }
        $utc = new \DateTimeZone('UTC');
        /** @var list<ProjectItem> $rows */
        $rows = $this->visible($projectId, $viewerId)
            ->andWhere('i.kind = :date')
            ->andWhere('i.sourceUid IN (:uids) OR i.uuid IN (:uuids) OR i.startAt IN (:starts)')
            ->setParameter('date', ProjectItem::KIND_DATE)
            ->setParameter('uids', $uids)
            ->setParameter('uuids', [] === $uuids ? [''] : $uuids)
            ->setParameter('starts', [] === $starts ? [''] : array_map(static fn (\DateTimeImmutable $at): string => $at->setTimezone($utc)->format('Y-m-d H:i:s'), $starts))
            ->orderBy('i.id', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $rows;
    }

    /**
     * @param list<string> $uuids
     *
     * @return list<string> those that are a task the viewer may see, in any state
     */
    public function tasksAmong(int $projectId, int $viewerId, array $uuids): array
    {
        if ([] === $uuids) {
            return [];
        }
        /** @var list<string> $found */
        $found = $this->visible($projectId, $viewerId)
            ->select('i.uuid')
            ->andWhere('i.kind = :task')
            ->andWhere('i.uuid IN (:uuids)')
            ->setParameter('task', ProjectItem::KIND_TASK)
            ->setParameter('uuids', $uuids)
            ->getQuery()
            ->getSingleColumnResult();

        return $found;
    }

    /**
     * When the dates start that came with the calendar files of one mail,
     * in any state.
     *
     * @return list<\DateTimeImmutable>
     */
    public function startsFromCalendarFilesOf(int $projectId, int $mailFileId): array
    {
        /** @var list<ProjectItem> $dates */
        $dates = $this->createQueryBuilder('i')
            ->innerJoin(ProjectFile::class, 'f', 'WITH', 'f.fileId = i.sourceId AND f.projectId = i.projectId')
            ->where('i.projectId = :project')
            ->andWhere('i.sourceKind = :file')
            ->andWhere('i.sourceUid IS NOT NULL')
            ->andWhere('f.parentFileId = :mail')
            ->setParameter('project', $projectId)
            ->setParameter('file', ProjectItem::SOURCE_FILE)
            ->setParameter('mail', $mailFileId)
            ->getQuery()
            ->getResult();

        return array_values(array_filter(array_map(static fn (ProjectItem $date): ?\DateTimeImmutable => $date->getStartAt(), $dates)));
    }

    /**
     * What a calendar subscription shows the person: the open and done dates
     * that ended after `$since` or repeat, and the open tasks with a due day.
     *
     * @return list<ProjectItem> the oldest first
     */
    public function forFeed(int $projectId, int $viewerId, \DateTimeImmutable $since): array
    {
        /** @var list<ProjectItem> $rows */
        $rows = $this->inFeed($projectId, $viewerId, $since)->getQuery()->getResult();

        return $rows;
    }

    /**
     * Everything of those items that a calendar file says, as plain columns:
     * equal while nothing changed, and far cheaper than the items.
     *
     * @return list<array<string, mixed>>
     */
    public function feedState(int $projectId, int $viewerId, \DateTimeImmutable $since): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->inFeed($projectId, $viewerId, $since)
            ->select('i.id, i.kind, i.state, i.title, i.detail, i.place, i.contact, i.startAt, i.endAt, i.allDay, i.rrule, i.updated')
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    /**
     * What the written status is about: the open tasks and dates everyone
     * in the project sees, in board order, cut in the database. An item
     * only its author sees is never part of a text all members read.
     *
     * @return list<ProjectItem>
     */
    public function openForStatus(int $projectId, int $limit): array
    {
        /** @var list<ProjectItem> $rows */
        $rows = $this->inBoardOrder($this->shared($projectId, [ProjectItem::KIND_TASK, ProjectItem::KIND_DATE]))
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * The newest decisions everyone in the project sees.
     *
     * @return list<ProjectItem>
     */
    public function latestDecisions(int $projectId, int $limit): array
    {
        /** @var list<ProjectItem> $rows */
        $rows = $this->shared($projectId, [ProjectItem::KIND_DECISION])
            ->orderBy('i.created', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * How many of the tasks a person sees are done, in one query whatever
     * the size of the project.
     *
     * @return array{done: int, total: int}
     */
    public function taskCounts(int $projectId, int $viewerId): array
    {
        /** @var list<array{state: string, n: int|string}> $rows */
        $rows = $this->visible($projectId, $viewerId)
            ->select('i.state AS state', 'COUNT(i.id) AS n')
            ->andWhere('i.kind = :task')
            ->andWhere('i.state IN (:states)')
            ->setParameter('task', ProjectItem::KIND_TASK)
            ->setParameter('states', [ProjectItem::STATE_OPEN, ProjectItem::STATE_DONE])
            ->groupBy('i.state')
            ->getQuery()
            ->getArrayResult();
        $counts = array_column($rows, 'n', 'state');
        $done = (int) ($counts[ProjectItem::STATE_DONE] ?? 0);

        return ['done' => $done, 'total' => $done + (int) ($counts[ProjectItem::STATE_OPEN] ?? 0)];
    }

    /**
     * @param list<string> $kinds
     */
    private function shared(int $projectId, array $kinds): QueryBuilder
    {
        return $this->createQueryBuilder('i')
            ->where('i.projectId = :project')
            ->andWhere('i.visibility = :shared')
            ->andWhere('i.state = :open')
            ->andWhere('i.kind IN (:kinds)')
            ->setParameter('project', $projectId)
            ->setParameter('shared', ProjectItem::VISIBILITY_PROJECT)
            ->setParameter('open', ProjectItem::STATE_OPEN)
            ->setParameter('kinds', $kinds);
    }

    /**
     * @param list<string> $states
     */
    private function confirmed(int $projectId, int $viewerId, array $states): QueryBuilder
    {
        return $this->visible($projectId, $viewerId)
            ->andWhere('i.state IN (:states)')
            ->andWhere('i.kind <> :note')
            ->setParameter('states', $states)
            ->setParameter('note', ProjectItem::KIND_NOTE);
    }

    private function notes(int $projectId, int $viewerId): QueryBuilder
    {
        return $this->visible($projectId, $viewerId)
            ->andWhere('i.kind = :note')
            ->andWhere('i.state = :open')
            ->setParameter('note', ProjectItem::KIND_NOTE)
            ->setParameter('open', ProjectItem::STATE_OPEN);
    }

    private function inFeed(int $projectId, int $viewerId, \DateTimeImmutable $since): QueryBuilder
    {
        return $this->visible($projectId, $viewerId)
            ->andWhere('(i.kind = :date AND i.state IN (:shown) AND i.startAt IS NOT NULL AND (i.rrule IS NOT NULL OR COALESCE(i.endAt, i.startAt) >= :since))'
                .' OR (i.kind = :task AND i.state = :open AND i.endAt IS NOT NULL)')
            ->setParameter('date', ProjectItem::KIND_DATE)
            ->setParameter('shown', [ProjectItem::STATE_OPEN, ProjectItem::STATE_DONE])
            ->setParameter('since', $since)
            ->setParameter('task', ProjectItem::KIND_TASK)
            ->setParameter('open', ProjectItem::STATE_OPEN)
            ->orderBy('i.id', 'ASC');
    }

    /** The plan order first, then by time, then the oldest first. */
    private function inBoardOrder(QueryBuilder $query): QueryBuilder
    {
        return $query
            ->addSelect('CASE WHEN i.sort IS NULL THEN 1 ELSE 0 END AS HIDDEN sortRank')
            ->addSelect('COALESCE(i.startAt, i.endAt) AS HIDDEN timeKey')
            ->addSelect('CASE WHEN COALESCE(i.startAt, i.endAt) IS NULL THEN 1 ELSE 0 END AS HIDDEN timeRank')
            ->orderBy('sortRank', 'ASC')
            ->addOrderBy('i.sort', 'ASC')
            ->addOrderBy('timeRank', 'ASC')
            ->addOrderBy('timeKey', 'ASC')
            ->addOrderBy('i.id', 'ASC');
    }

    /** The items a person sees and asked for; without a state, what was dropped is left out. */
    private function asked(int $projectId, int $viewerId, ?string $kind, ?string $state, bool $waitingOnly): QueryBuilder
    {
        $query = $this->visible($projectId, $viewerId);
        if (null !== $kind) {
            $query->andWhere('i.kind = :kind')->setParameter('kind', $kind);
        }
        if (null !== $state) {
            $query->andWhere('i.state = :state')->setParameter('state', $state);
        } else {
            $query->andWhere('i.state <> :dropped')->setParameter('dropped', ProjectItem::STATE_DROPPED);
        }
        if ($waitingOnly) {
            $query->andWhere('i.waitingSince IS NOT NULL');
        }

        return $query;
    }

    private function visible(int $projectId, int $viewerId): QueryBuilder
    {
        return $this->createQueryBuilder('i')
            ->where('i.projectId = :project')
            ->andWhere('(i.visibility = :shared OR i.createdBy = :viewer)')
            ->setParameter('project', $projectId)
            ->setParameter('shared', ProjectItem::VISIBILITY_PROJECT)
            ->setParameter('viewer', $viewerId);
    }
}
