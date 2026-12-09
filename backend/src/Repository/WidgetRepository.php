<?php

namespace App\Repository;

use App\Entity\Widget;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Widget>
 */
class WidgetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Widget::class);
    }

    public function save(Widget $widget, bool $flush = false): void
    {
        $this->getEntityManager()->persist($widget);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Widget $widget, bool $flush = false): void
    {
        $this->getEntityManager()->remove($widget);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Find widget by widgetId (public ID).
     */
    public function findByWidgetId(string $widgetId): ?Widget
    {
        return $this->findOneBy(['widgetId' => $widgetId]);
    }

    /**
     * Alias for findByWidgetId.
     */
    public function findOneByWidgetId(string $widgetId): ?Widget
    {
        return $this->findByWidgetId($widgetId);
    }

    /**
     * Find all widgets for a user.
     */
    public function findByOwner(int $ownerId): array
    {
        return $this->createQueryBuilder('w')
            ->where('w.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->orderBy('w.created', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function countForOwnerAndAgent(int $ownerId, int $agentId): int
    {
        return (int) $this->createQueryBuilder('w')
            ->select('COUNT(w.id)')
            ->where('w.ownerId = :ownerId')
            ->andWhere('w.agentId = :agentId')
            ->setParameter('ownerId', $ownerId)
            ->setParameter('agentId', $agentId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Alias for findByOwner.
     */
    public function findByOwnerId(int $ownerId): array
    {
        return $this->findByOwner($ownerId);
    }

    /**
     * Find active widgets for a user.
     */
    public function findActiveByOwner(int $ownerId): array
    {
        return $this->createQueryBuilder('w')
            ->where('w.ownerId = :ownerId')
            ->andWhere('w.status = :status')
            ->setParameter('ownerId', $ownerId)
            ->setParameter('status', 'active')
            ->orderBy('w.created', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Names of the owner's widgets by the topic they answer with, in one query.
     * A topic two widgets share (the default one) names neither, so it is left out.
     *
     * @param list<string> $topics
     *
     * @return array<string, string> topic => widget name
     */
    public function findNamesByTaskPromptTopics(int $ownerId, array $topics): array
    {
        if ([] === $topics) {
            return [];
        }

        /** @var list<array{topic: string, name: string}> $rows */
        $rows = $this->createQueryBuilder('w')
            ->select('w.taskPromptTopic AS topic', 'w.name AS name')
            ->where('w.ownerId = :ownerId')
            ->andWhere('w.taskPromptTopic IN (:topics)')
            ->setParameter('ownerId', $ownerId)
            ->setParameter('topics', $topics)
            ->getQuery()
            ->getArrayResult();

        $names = [];
        foreach ($rows as $row) {
            $names[$row['topic']][] = $row['name'];
        }

        return array_map(
            static fn (array $widgetNames): string => $widgetNames[0],
            array_filter($names, static fn (array $widgetNames): bool => 1 === count($widgetNames)),
        );
    }

    /**
     * Names of the owner's widgets by public id, in one query.
     *
     * @param list<string> $widgetIds
     *
     * @return array<string, string> widget id => name
     */
    public function findNamesByWidgetIds(int $ownerId, array $widgetIds): array
    {
        if ([] === $widgetIds) {
            return [];
        }

        /** @var list<array{widgetId: string, name: string}> $rows */
        $rows = $this->createQueryBuilder('w')
            ->select('w.widgetId AS widgetId', 'w.name AS name')
            ->where('w.ownerId = :ownerId')
            ->andWhere('w.widgetId IN (:widgetIds)')
            ->setParameter('ownerId', $ownerId)
            ->setParameter('widgetIds', $widgetIds)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'name', 'widgetId');
    }

    /**
     * Count widgets for a user.
     */
    public function countByOwner(int $ownerId): int
    {
        return $this->createQueryBuilder('w')
            ->select('COUNT(w.id)')
            ->where('w.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
