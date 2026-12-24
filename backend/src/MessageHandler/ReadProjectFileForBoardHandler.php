<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ReadProjectFileForBoard;
use App\Service\Project\Board\ProjectBoardFileReader;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Reads one project file for the board. The files of one project are read
 * one after the other, so the second of two offers is read against what the
 * first one proposed, and the same file added twice is read once. A file
 * whose turn has not come goes back into the queue, so a project with many
 * files never holds a worker that another project needs.
 *
 * A call that failed throws: the queue tries again later, and the file goes
 * on where it stopped.
 */
#[AsMessageHandler]
final readonly class ReadProjectFileForBoardHandler
{
    public const LOCK_PREFIX = 'project-board-files-';

    /** Longer than the longest answer of a provider (600 s); taken anew after every part of a file. */
    private const LOCK_SECONDS = 900;
    private const AGAIN_IN_MS = 10_000;

    public function __construct(
        private ProjectBoardFileReader $reader,
        private LockFactory $locks,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ReadProjectFileForBoard $message): void
    {
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$message->projectId, self::LOCK_SECONDS);
        if (!$lock->acquire()) {
            // A new message, not a retry: waiting must not use up the tries of a failed call.
            $this->bus->dispatch($message, [new DelayStamp(self::AGAIN_IN_MS)]);

            return;
        }
        try {
            $this->reader->read($message->projectId, $message->fileId, static fn () => $lock->refresh());
        } finally {
            $lock->release();
        }
    }
}
