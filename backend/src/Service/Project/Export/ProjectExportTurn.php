<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use App\Service\Project\ProjectException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * One export at a time per person (§0 #152): a large download holds a
 * worker until it is through.
 */
final readonly class ProjectExportTurn
{
    private const TTL_SECONDS = 300;

    public function __construct(private LockFactory $locks)
    {
    }

    public function isTaken(int $userId): bool
    {
        $lock = $this->lock($userId);
        if (!$lock->acquire()) {
            return true;
        }
        $lock->release();

        return false;
    }

    /** @throws ProjectException while another export of this person runs */
    public function take(int $userId): LockInterface
    {
        $lock = $this->lock($userId);
        if (!$lock->acquire()) {
            throw ProjectException::rateLimited('Another export is still running. Wait until it is done.', ProjectException::EXPORT_RUNNING);
        }

        return $lock;
    }

    /** A download that takes longer than the lock lives keeps its turn; losing it is no reason to stop. */
    public function keep(LockInterface $lock): void
    {
        try {
            $lock->refresh();
        } catch (LockException) {
        }
    }

    private function lock(int $userId): LockInterface
    {
        return $this->locks->createLock('project-export-'.$userId, self::TTL_SECONDS);
    }
}
