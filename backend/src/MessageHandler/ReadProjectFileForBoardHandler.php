<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ReadProjectFileForBoard;
use App\Service\Project\Board\ProjectBoardFileCatchUp;
use App\Service\Project\Board\ProjectBoardFileDispatcher;
use App\Service\Project\Board\ProjectBoardFileReader;
use App\Service\Project\Board\ProjectBoardFileReading;
use Psr\Log\LoggerInterface;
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
 * A file that could not be read to its end is not lost: it comes back by
 * itself and goes on where it stopped, every few hours while the person's
 * budget is used up or the board is full, and after a longer and longer
 * pause while the model gives no answer. Its row says what it waits for, so
 * the page can say it too, and opening the project brings it back earlier
 * once the obstacle is gone ({@see ProjectBoardFileCatchUp}).
 */
#[AsMessageHandler]
final readonly class ReadProjectFileForBoardHandler
{
    public const LOCK_PREFIX = 'project-board-files-';

    /** Longer than the longest answer of a provider (600 s); taken anew after every part of a file. */
    private const LOCK_SECONDS = 900;
    private const AGAIN_IN_MS = 10_000;
    private const WAIT_MS = 6 * 3_600_000;
    private const FAILED_MS = 30_000;

    /** About three days of a provider that does not answer. A file it never answers must not cost a call for ever. */
    private const FAILURES_MAX = 20;

    /** A provider that misses an answer or two is not worth a word on the page. */
    private const FAILURES_SILENT = 2;

    public function __construct(
        private ProjectBoardFileReader $reader,
        private LockFactory $locks,
        private ProjectBoardFileDispatcher $queue,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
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
            if ($this->queue->isSuperseded($message)) {
                return;
            }
            $reading = $this->reader->read($message->projectId, $message->fileId, static fn () => $lock->refresh());
        } finally {
            $lock->release();
        }
        match ($reading) {
            ProjectBoardFileReading::Done => null,
            ProjectBoardFileReading::NoBudget, ProjectBoardFileReading::Full => $this->queue->again($message, $reading, 0, self::WAIT_MS),
            ProjectBoardFileReading::NoAnswer => $this->afterFailure($message),
        };
    }

    private function afterFailure(ReadProjectFileForBoard $message): void
    {
        $failures = $message->failures + 1;
        if ($failures > self::FAILURES_MAX) {
            $this->logger->error('ReadProjectFileForBoard: the model never answered, the file is left until the project is opened again', ['file' => $message->fileId]);
            $this->queue->giveUp($message);

            return;
        }
        // 30 seconds, 1 minute, 2 minutes ... up to the pause of a file that waits.
        $pause = min(self::WAIT_MS, self::FAILED_MS * 2 ** ($failures - 1));
        $this->queue->again($message, $failures > self::FAILURES_SILENT ? ProjectBoardFileReading::NoAnswer : null, $failures, $pause);
    }
}
