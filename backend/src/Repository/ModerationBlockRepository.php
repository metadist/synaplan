<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ModerationBlock;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ModerationBlock>
 */
class ModerationBlockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ModerationBlock::class);
    }

    public function findFor(string $contentType, int $contentId): ?ModerationBlock
    {
        return $this->findOneBy(['contentType' => $contentType, 'contentId' => $contentId]);
    }

    public function isBlocked(string $contentType, int $contentId): bool
    {
        return null !== $this->findFor($contentType, $contentId);
    }

    /**
     * Content ids of one type that are blocked, out of the given ids.
     *
     * @param list<int> $contentIds
     *
     * @return list<int>
     */
    public function blockedIds(string $contentType, array $contentIds): array
    {
        if ([] === $contentIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('b')
            ->select('b.contentId')
            ->andWhere('b.contentType = :type')
            ->andWhere('b.contentId IN (:ids)')
            ->setParameter('type', $contentType)
            ->setParameter('ids', $contentIds)
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_map('intval', $rows));
    }

    /** Blocks on the content of one owner; used when the account is deleted. */
    public function deleteByOwner(int $ownerId): void
    {
        $this->createQueryBuilder('b')
            ->delete()
            ->where('b.ownerId = :owner')
            ->setParameter('owner', $ownerId)
            ->getQuery()
            ->execute();
    }

    public function save(ModerationBlock $block): void
    {
        $this->getEntityManager()->persist($block);
        $this->getEntityManager()->flush();
    }

    public function remove(ModerationBlock $block): void
    {
        $this->getEntityManager()->remove($block);
        $this->getEntityManager()->flush();
    }
}
