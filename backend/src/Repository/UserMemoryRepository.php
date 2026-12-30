<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\UserMemory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserMemory>
 */
final class UserMemoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserMemory::class);
    }

    public function save(UserMemory $memory, bool $flush = true): void
    {
        $this->getEntityManager()->persist($memory);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(UserMemory $memory, bool $flush = true): void
    {
        $this->getEntityManager()->remove($memory);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function flush(): void
    {
        $this->getEntityManager()->flush();
    }

    public function findForUser(int $memoryId, int $userId): ?UserMemory
    {
        return $this->findOneBy([
            'id' => $memoryId,
            'userId' => $userId,
            'active' => true,
        ]);
    }

    /**
     * @return list<UserMemory>
     */
    public function findActiveForUser(int $userId, ?string $category = null, ?string $namespace = null, int $limit = 1000): array
    {
        $qb = $this->createQueryBuilder('m')
            ->where('m.userId = :userId')
            ->andWhere('m.active = true')
            ->setParameter('userId', $userId)
            ->orderBy('m.updated', 'DESC')
            ->setMaxResults($limit);

        if (null !== $category) {
            $qb->andWhere('m.category = :category')
                ->setParameter('category', $category);
        }
        if (null !== $namespace) {
            $qb->andWhere('m.namespace = :namespace')
                ->setParameter('namespace', $namespace);
        }

        /** @var list<UserMemory> $memories */
        $memories = $qb->getQuery()->getResult();

        return $memories;
    }

    /**
     * Active feedback entries of other users that reference the given messages.
     * Used by share-revoke cleanup: content taken from somebody else's
     * conversation must not outlive the grant (#2068).
     *
     * @param list<int> $messageIds
     *
     * @return list<UserMemory>
     */
    public function findFeedbackReferencingMessages(array $messageIds, int $excludeUserId): array
    {
        if ([] === $messageIds) {
            return [];
        }

        /** @var list<UserMemory> $memories */
        $memories = $this->feedbackReferencingMessages($messageIds, $excludeUserId)->getQuery()->getResult();

        return $memories;
    }

    /**
     * Deletes the entries {@see self::findFeedbackReferencingMessages()} finds.
     *
     * @param list<int> $messageIds
     *
     * @return list<array{id: int, userId: int, namespace: string|null}> what was deleted, for the vector index
     */
    public function deleteFeedbackReferencingMessages(array $messageIds, int $excludeUserId): array
    {
        if ([] === $messageIds) {
            return [];
        }

        /** @var list<array{id: int, userId: int, namespace: string|null}> $entries */
        $entries = $this->feedbackReferencingMessages($messageIds, $excludeUserId)
            ->select('m.id AS id', 'm.userId AS userId', 'm.namespace AS namespace')
            ->getQuery()
            ->getArrayResult();
        if ([] !== $entries) {
            $this->createQueryBuilder('m')
                ->delete()
                ->where('m.id IN (:ids)')
                ->setParameter('ids', array_column($entries, 'id'))
                ->getQuery()
                ->execute();
        }

        return $entries;
    }

    /**
     * @param list<int> $messageIds
     */
    private function feedbackReferencingMessages(array $messageIds, int $excludeUserId): QueryBuilder
    {
        return $this->createQueryBuilder('m')
            ->where('m.messageId IN (:messageIds)')
            ->andWhere('m.userId != :excludeUserId')
            ->andWhere('m.active = true')
            ->andWhere('m.category IN (:categories)')
            ->setParameter('messageIds', $messageIds)
            ->setParameter('excludeUserId', $excludeUserId)
            ->setParameter('categories', ['feedback_negative', 'feedback_positive', 'feedback_false_positive']);
    }

    /**
     * The user's active memories and when each was last changed.
     *
     * @return array<int, int> memory id => unix time of its last change
     */
    public function findActiveChangeTimes(int $userId): array
    {
        /** @var list<array{id: int|string, updated: int|string}> $rows */
        $rows = $this->createQueryBuilder('m')
            ->select('m.id AS id', 'm.updated AS updated')
            ->where('m.userId = :userId')
            ->andWhere('m.active = true')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getArrayResult();

        $changed = [];
        foreach ($rows as $row) {
            $changed[(int) $row['id']] = (int) $row['updated'];
        }

        return $changed;
    }

    /**
     * The user's active memories among these ids, as they are stored now.
     *
     * @param list<int> $ids
     *
     * @return array<int, UserMemory> by id
     */
    public function findActiveByIds(int $userId, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<UserMemory> $rows */
        $rows = $this->createQueryBuilder('m')
            ->where('m.userId = :userId')
            ->andWhere('m.active = true')
            ->andWhere('m.id IN (:ids)')
            ->setParameter('userId', $userId)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $byId = [];
        foreach ($rows as $row) {
            $byId[$row->getId()] = $row;
        }

        return $byId;
    }

    public function countActiveForUser(int $userId): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->where('m.userId = :userId')
            ->andWhere('m.active = true')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<UserMemory>
     */
    public function findActiveBatchAfterId(int $afterId, int $limit): array
    {
        /** @var list<UserMemory> $memories */
        $memories = $this->createQueryBuilder('m')
            ->where('m.active = true')
            ->andWhere('m.id > :afterId')
            ->setParameter('afterId', $afterId)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $memories;
    }

    /**
     * @return list<string|null>
     */
    public function findActiveNamespaces(): array
    {
        /** @var list<array{namespace: string|null}> $rows */
        $rows = $this->createQueryBuilder('m')
            ->select('DISTINCT m.namespace AS namespace')
            ->where('m.active = true')
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): ?string => $row['namespace'],
            $rows,
        );
    }

    public function deleteAllForUser(int $userId): int
    {
        return $this->createQueryBuilder('m')
            ->delete()
            ->where('m.userId = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute();
    }
}
