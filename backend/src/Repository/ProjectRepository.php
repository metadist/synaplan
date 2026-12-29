<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Project>
 */
final class ProjectRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Project::class);
    }

    /**
     * @return list<Project>
     */
    public function findByOwner(int $userId): array
    {
        /** @var list<Project> $rows */
        $rows = $this->createQueryBuilder('p')
            ->where('p.userId = :user')
            ->setParameter('user', $userId)
            // Pinned projects first (the API promises that order), then the most recently changed.
            ->addSelect('CASE WHEN p.pinnedAt IS NULL THEN 1 ELSE 0 END AS HIDDEN pinRank')
            ->orderBy('pinRank', 'ASC')
            ->addOrderBy('p.updated', 'DESC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * The knowledge folder keys of every project this account owns.
     *
     * @return list<string>
     */
    public function groupKeysByOwner(int $userId): array
    {
        /** @var list<array{uuid: string}> $rows */
        $rows = $this->createQueryBuilder('p')
            ->select('p.uuid AS uuid')
            ->where('p.userId = :user')
            ->setParameter('user', $userId)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): string => Project::GROUP_KEY_PREFIX.$row['uuid'], $rows);
    }

    public function findOwned(string $uuid, int $userId): ?Project
    {
        $project = $this->findOneBy(['uuid' => $uuid, 'userId' => $userId]);

        return $project instanceof Project ? $project : null;
    }

    public function findById(int $id): ?Project
    {
        $project = $this->find($id);

        return $project instanceof Project ? $project : null;
    }

    /**
     * The currency stored for a project now, its row held until the
     * transaction ends.
     */
    public function lockedCurrency(int $id): ?string
    {
        /** @var array{currency: string|null}|null $row */
        $row = $this->createQueryBuilder('p')
            ->select('p.currency')
            ->where('p.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $row['currency'] ?? null;
    }

    public function countByOwner(int $userId): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.userId = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
