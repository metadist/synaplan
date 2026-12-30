<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Repository\FileIndexingQuery;
use Symfony\Component\Lock\LockFactory;

/**
 * One lock per file so a delete and an in-flight index cannot pass each other.
 * A write that arrives after the deletion marker is dropped.
 */
final readonly class CloudFileIndexGuard
{
    public function __construct(
        private LockFactory $locks,
        private FileIndexingQuery $files,
    ) {
    }

    public function exclusive(int $fileId, callable $work): mixed
    {
        return $this->exclusiveAll([$fileId], $work);
    }

    /**
     * @param list<int> $fileIds
     */
    public function exclusiveAll(array $fileIds, callable $work): mixed
    {
        $ids = array_unique($fileIds);
        sort($ids);
        $locks = [];
        foreach ($ids as $id) {
            $lock = $this->locks->createLock('cloud-file-index:'.$id, 30);
            $lock->acquire(true);
            $locks[] = $lock;
        }
        try {
            return $work();
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    public function allowsWrite(int $fileId): bool
    {
        return !$this->files->isDeletedAtSource($fileId);
    }
}
