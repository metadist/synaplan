<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\RefreshProjectStatusCommand;
use App\Service\Project\Status\ProjectStatusWriter;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Writes the status of one project's board. The jobs of one project run
 * one after the other, so two of them never write over each other. A
 * failure is logged and the job ends: a retry would pay for the model call
 * again, and the next change or the next day's opening writes the status
 * anyway.
 */
#[AsMessageHandler]
final readonly class RefreshProjectStatusCommandHandler
{
    private const LOCK_PREFIX = 'project-status-';

    /** Longer than one call of the model and its write. */
    private const LOCK_SECONDS = 180;

    public function __construct(
        private ProjectStatusWriter $writer,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RefreshProjectStatusCommand $command): void
    {
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$command->projectId, self::LOCK_SECONDS);
        try {
            $lock->acquire(true);
            if ($command->opened) {
                // A message queued before an update has no language yet.
                $this->writer->whenOpened($command->projectId, $command->userId, $command->language ?? null);
            } else {
                $this->writer->afterChange($command->projectId, $command->userId, $command->logId);
            }
        } catch (\Throwable $e) {
            $this->logger->error('RefreshProjectStatusCommandHandler: the status was not written', ['project_id' => $command->projectId, 'error' => $e->getMessage()]);
        } finally {
            $lock->release();
        }
    }
}
