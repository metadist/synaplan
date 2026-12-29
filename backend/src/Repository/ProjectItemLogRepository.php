<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProjectItemLog>
 */
final class ProjectItemLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProjectItemLog::class);
    }

    /**
     * @return list<ProjectItemLog> oldest first
     */
    public function forItem(int $itemId): array
    {
        /** @var list<ProjectItemLog> $rows */
        $rows = $this->findBy(['itemId' => $itemId], ['id' => 'ASC']);

        return $rows;
    }

    /**
     * What happened to items since then, one item after the other and each
     * oldest first, read row by row: only what the board's rates are counted
     * from, nothing of what an item says.
     *
     * @return iterable<array{item: int, action: string, stage: int|null, message: int|null}>
     */
    public function eventsSince(\DateTimeImmutable $since): iterable
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT BITEMID, BACTION, BSTAGE, BMESSAGEID FROM BPROJECTITEMLOG WHERE BCREATED >= :since ORDER BY BITEMID, BID'
        );
        $statement->bindValue('since', $since->format('Y-m-d H:i:s'));
        foreach ($statement->executeQuery()->iterateAssociative() as $row) {
            yield [
                'item' => (int) $row['BITEMID'],
                'action' => (string) $row['BACTION'],
                'stage' => null === $row['BSTAGE'] ? null : (int) $row['BSTAGE'],
                'message' => null === $row['BMESSAGEID'] ? null : (int) $row['BMESSAGEID'],
            ];
        }
    }

    /**
     * What items were before each of their changes, one item after the
     * other and each oldest first.
     *
     * @param list<int> $itemIds
     *
     * @return iterable<array{0: int, 1: array<string, mixed>}> the item's id and its fields
     */
    public function beforeOfItems(array $itemIds): iterable
    {
        if ([] === $itemIds) {
            return;
        }
        /** @var iterable<array{itemId: int|string, before: array<string, mixed>}> $rows */
        $rows = $this->createQueryBuilder('l')
            ->select('l.itemId, l.before')
            ->where('l.itemId IN (:ids)')
            ->andWhere('l.before IS NOT NULL')
            ->setParameter('ids', $itemIds)
            ->orderBy('l.itemId', 'ASC')
            ->addOrderBy('l.id', 'ASC')
            ->getQuery()
            ->toIterable([], Query::HYDRATE_ARRAY);
        foreach ($rows as $row) {
            yield [(int) $row['itemId'], $row['before']];
        }
    }

    /** Whether the extraction of this answer already wrote something: a retried job writes nothing twice. */
    public function hasForMessage(int $projectId, int $messageId): bool
    {
        return null !== $this->findOneBy(['projectId' => $projectId, 'messageId' => $messageId]);
    }

    /**
     * The rows that added an item under this answer at this stage.
     *
     * @return list<ProjectItemLog>
     */
    public function addedUnder(int $projectId, int $messageId, int $stage): array
    {
        /** @var list<ProjectItemLog> $rows */
        $rows = $this->findBy(['projectId' => $projectId, 'messageId' => $messageId, 'action' => ProjectItemLog::ACTION_CREATED, 'stage' => $stage], ['id' => 'ASC']);

        return $rows;
    }

    /** Whether the run of this answer wrote a plan under it: the plan is then what the exchange put on the board. */
    public function hasPlanForMessage(int $projectId, int $messageId): bool
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.projectId = :project')
            ->andWhere('l.messageId = :message')
            ->andWhere('l.runId IS NOT NULL')
            ->setParameter('project', $projectId)
            ->setParameter('message', $messageId)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * What one person's answers wrote, with the undos of it.
     *
     * @param list<int> $messageIds
     *
     * @return list<ProjectItemLog> oldest first
     */
    public function ofAnswers(int $projectId, int $userId, array $messageIds): array
    {
        if ([] === $messageIds) {
            return [];
        }
        /** @var list<ProjectItemLog> $rows */
        $rows = $this->findBy(['projectId' => $projectId, 'byUserId' => $userId, 'messageId' => $messageIds], ['id' => 'ASC']);

        return $rows;
    }

    /**
     * The id of the newest row of a project that is one of these actions, null when it has none.
     *
     * @param list<string> $actions
     */
    public function latestIdOf(int $projectId, array $actions): ?int
    {
        $id = $this->createQueryBuilder('l')
            ->select('MAX(l.id)')
            ->where('l.projectId = :project')
            ->andWhere('l.action IN (:actions)')
            ->setParameter('project', $projectId)
            ->setParameter('actions', $actions)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $id ? null : (int) $id;
    }

    /**
     * Whether anything was written in the project after this row that is
     * not this person's answer: another answer, a file, a change by hand.
     */
    public function othersWroteAfter(int $projectId, int $rowId, int $userId, int $messageId): bool
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.projectId = :project')
            ->andWhere('l.id > :row')
            ->andWhere('l.messageId IS NULL OR l.messageId <> :message OR l.byUserId IS NULL OR l.byUserId <> :user')
            ->setParameter('project', $projectId)
            ->setParameter('row', $rowId)
            ->setParameter('message', $messageId)
            ->setParameter('user', $userId)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * Takes one note out of the `before` of every row of a project that
     * has it. A `before` that held nothing else is empty again.
     *
     * @param string $key a key at the top of `before`, letters and digits
     */
    public function withoutNote(int $projectId, string $key): void
    {
        if (!ctype_alnum($key)) {
            throw new \InvalidArgumentException('A note is named by letters and digits.');
        }
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BPROJECTITEMLOG SET BBEFORE = NULLIF(JSON_REMOVE(BBEFORE, :path), :empty)'
            .' WHERE BPROJECTID = :project AND BBEFORE IS NOT NULL AND JSON_EXISTS(BBEFORE, :path)'
        );
        $statement->bindValue('path', '$.'.$key);
        $statement->bindValue('empty', '{}');
        $statement->bindValue('project', $projectId, ParameterType::INTEGER);
        $statement->executeStatement();
    }

    /**
     * The newest row of a project that is one of these actions.
     *
     * @param list<string> $actions
     */
    public function latestOf(int $projectId, array $actions): ?ProjectItemLog
    {
        return $this->findOneBy(['projectId' => $projectId, 'action' => $actions], ['id' => 'DESC']);
    }

    /**
     * The rows of a project's items of one kind that are one of these actions.
     *
     * @param list<string> $actions
     *
     * @return list<ProjectItemLog> newest first
     */
    public function ofKind(int $projectId, string $kind, array $actions, int $limit): array
    {
        /** @var list<ProjectItemLog> $rows */
        $rows = $this->createQueryBuilder('l')
            ->innerJoin(ProjectItem::class, 'i', 'WITH', 'i.id = l.itemId')
            ->where('l.projectId = :project')
            ->andWhere('i.projectId = :project')
            ->andWhere('i.kind = :kind')
            ->andWhere('l.action IN (:actions)')
            ->setParameter('project', $projectId)
            ->setParameter('kind', $kind)
            ->setParameter('actions', $actions)
            ->orderBy('l.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function latestOfItem(int $itemId): ?ProjectItemLog
    {
        return $this->findOneBy(['itemId' => $itemId], ['id' => 'DESC']);
    }

    /**
     * @param list<int> $itemIds
     *
     * @return array<int, ProjectItemLog> item id => its newest row
     */
    public function latestOfItems(array $itemIds): array
    {
        if ([] === $itemIds) {
            return [];
        }
        /** @var list<ProjectItemLog> $rows */
        $rows = $this->createQueryBuilder('l')
            ->where('l.id IN (SELECT MAX(m.id) FROM '.ProjectItemLog::class.' m WHERE m.itemId IN (:ids) GROUP BY m.itemId)')
            ->setParameter('ids', $itemIds)
            ->getQuery()
            ->getResult();
        $latest = [];
        foreach ($rows as $row) {
            $latest[$row->getItemId()] = $row;
        }

        return $latest;
    }
}
