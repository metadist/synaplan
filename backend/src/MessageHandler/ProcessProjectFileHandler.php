<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ProcessProjectFile;
use App\Service\Project\Board\ProjectBoardFileDispatcher;
use App\Service\Project\File\ProjectFileUnit;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One file is never worked on by two workers at once: a second message for
 * it waits for nothing and leaves, so nobody pays twice for one read. The
 * unit loads the file after the lock is taken, so it sees what the worker
 * before it wrote. Then the project's board reads the file, in a job of its
 * own.
 */
#[AsMessageHandler]
final readonly class ProcessProjectFileHandler
{
    public const LOCK_PREFIX = 'project-file-unit-';
    /** A unit may wait for the project's sorter and then make its own call: two provider timeouts and room. */
    private const LOCK_SECONDS = 1800;

    public function __construct(
        private ProjectFileUnit $unit,
        private LockFactory $locks,
        private ProjectBoardFileDispatcher $board,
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
        $this->board->indexed($message->projectId, $message->fileId);
    }
}
