<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ProcessProjectFile;
use App\Service\Project\File\ProjectFileUnit;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One file is never worked on by two workers at once: a second message for
 * it waits for nothing and leaves, so nobody pays twice for one read. The
 * unit loads the file after the lock is taken, so it sees what the worker
 * before it wrote.
 */
#[AsMessageHandler]
final readonly class ProcessProjectFileHandler
{
    public const LOCK_PREFIX = 'project-file-unit-';
    private const LOCK_SECONDS = 900;

    public function __construct(
        private ProjectFileUnit $unit,
        private LockFactory $locks,
    ) {
    }

    public function __invoke(ProcessProjectFile $message): void
    {
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$message->fileId, self::LOCK_SECONDS);
        if (!$lock->acquire()) {
            return;
        }
        try {
            $this->unit->run($message->projectId, $message->fileId);
        } finally {
            $lock->release();
        }
    }
}
