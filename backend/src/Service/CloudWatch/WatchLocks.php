<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * What the workers and the sweep must not do at the same time.
 */
final readonly class WatchLocks
{
    /** Longer than the sweep waits for a running file, so a slow one is not joined by a second worker. */
    private const WORK_SECONDS = 3600;
    private const STORE_SECONDS = 60;
    /** The scheduler stops a sweep after 300 seconds. */
    private const SWEEP_SECONDS = 330;

    public function __construct(private LockFactory $locks)
    {
    }

    /** The runs of one task follow each other: they share its chat and its count of failures. */
    public function ofTask(CloudWatch $watch): SharedLockInterface
    {
        return $this->locks->createLock('watched-task-run-'.($watch->getTaskId() ?? 'of-watch-'.$watch->getId()), self::WORK_SECONDS);
    }

    /** One file is read by one worker, whatever watch or version it is read for. */
    public function ofFile(int $fileId): SharedLockInterface
    {
        return $this->locks->createLock('watched-file-read-'.$fileId, self::WORK_SECONDS);
    }

    /** One cloud file becomes one file, also when two watches send it at the same time. */
    public function ofCloudFile(int $ownerId, string $instanceId, string $sourceId): SharedLockInterface
    {
        return $this->locks->createLock('watched-file-store-'.$ownerId.'-'.hash('sha256', $instanceId."\n".$sourceId), self::STORE_SECONDS);
    }

    /** Who takes one of the last places in a person's limit for reading files is decided one after the other. */
    public function ofReadingLimit(int $ownerId): SharedLockInterface
    {
        return $this->locks->createLock('watched-file-reading-limit-'.$ownerId, self::STORE_SECONDS);
    }

    /** One sweep at a time, however many schedulers there are. */
    public function ofSweep(): SharedLockInterface
    {
        return $this->locks->createLock('cloud-watches-sweep', self::SWEEP_SECONDS);
    }
}
