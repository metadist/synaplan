<?php

declare(strict_types=1);

namespace App\Service\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Lets a job that works through many rows go on after one of them failed.
 *
 * A failed write closes the entity manager. A deadlock does more: the
 * database takes the whole transaction back, the savepoints of nested ones
 * with it, and the connection still counts itself inside a transaction. All
 * it writes from then on would fail or never be committed.
 */
final readonly class EntityManagerRecovery
{
    public function __construct(
        private EntityManagerInterface $em,
        private ManagerRegistry $doctrine,
    ) {
    }

    /**
     * Call it after each row, outside of any transaction. Every loaded
     * entity is forgotten.
     */
    public function betweenRows(): void
    {
        $this->em->clear();
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            // Opens again with the next query, outside of any transaction.
            $connection->close();
        }
        if (!$this->em->isOpen()) {
            $this->doctrine->resetManager();
        }
    }
}
