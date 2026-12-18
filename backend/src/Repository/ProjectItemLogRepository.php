<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProjectItemLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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

    /** Whether the extraction of this answer already wrote something: a retried job writes nothing twice. */
    public function hasForMessage(int $projectId, int $messageId): bool
    {
        return null !== $this->findOneBy(['projectId' => $projectId, 'messageId' => $messageId]);
    }
}
