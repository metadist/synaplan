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
     * The knowledge folder keys of every project this account owns, and of
     * the projects of others its files lie in.
     *
     * @return list<string>
     */
    public function folderKeysInAccount(int $userId): array
    {
        /** @var list<array{uuid: string}> $rows */
        $rows = $this->createQueryBuilder('p')
            ->select('p.uuid AS uuid')
            ->where('p.userId = :user')
            ->setParameter('user', $userId)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $joined = $this->getEntityManager()->getConnection()->prepare('SELECT DISTINCT BGROUPKEY FROM BFILES WHERE BUSERID = :user AND BGROUPKEY LIKE :shape');
        $joined->bindValue('user', $userId);
        $joined->bindValue('shape', Project::GROUP_KEY_LIKE);

        return array_values(array_unique([
            ...array_map(static fn (array $row): string => Project::GROUP_KEY_PREFIX.$row['uuid'], $rows),
            ...array_map(strval(...), $joined->executeQuery()->fetchFirstColumn()),
        ]));
    }

    public function findOwned(string $uuid, int $userId): ?Project
    {
        $project = $this->findOneBy(['uuid' => $uuid, 'userId' => $userId]);

        return $project instanceof Project ? $project : null;
    }

    public function findByUuid(string $uuid): ?Project
    {
        $project = $this->findOneBy(['uuid' => $uuid]);

        return $project instanceof Project ? $project : null;
    }

    /**
     * @param list<string> $uuids
     *
     * @return list<Project> the most recently changed first
     */
    public function findByUuids(array $uuids): array
    {
        /** @var list<Project> $rows */
        $rows = [] === $uuids ? [] : $this->findBy(['uuid' => $uuids], ['updated' => 'DESC', 'id' => 'DESC']);

        return $rows;
    }

    public function findById(int $id): ?Project
    {
        $project = $this->find($id);

        return $project instanceof Project ? $project : null;
    }

    /**
     * The project as it is stored now, its row held until the transaction
     * ends. It is the object this entity manager manages: the one the
     * caller has when that is managed, read again; else a new one.
     *
     * What Doctrine remembers as stored is read again with it. A writer
     * that loaded the project before a long model call would otherwise
     * compare a value it sets with the one it loaded: set back to that
     * value after somebody cleared it in between, it would not be written.
     * What this process changed on the project and has not flushed is read
     * over, and no setter runs, so the project is not touched as edited.
     */
    public function held(int $id): ?Project
    {
        $project = $this->find($id, LockMode::PESSIMISTIC_WRITE);

        return $project instanceof Project ? $project : null;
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
