<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectFile;
use App\Message\ReadProjectFileForBoard;
use App\Repository\ProjectFileRepository;
use App\Service\Project\ProjectsAccess;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues the reading of a project file for the board once the background
 * unit is done with it. With the board off for the person who added the
 * file nothing is queued. A document the assistant made in a chat is left
 * out: what it says came from that chat, which the board has read already.
 * A failed dispatch is logged and never reaches the file.
 */
final readonly class ProjectBoardFileDispatcher
{
    public function __construct(
        private ProjectsAccess $access,
        private ProjectFileRepository $rows,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function indexed(int $projectId, int $fileId): void
    {
        try {
            $row = $this->rows->findInProject($projectId, $fileId);
            if (!$row instanceof ProjectFile || !self::isDue($row) || !$this->access->allowsBoardOwner($row->getAddedBy())) {
                return;
            }
            $this->bus->dispatch(new ReadProjectFileForBoard($projectId, $fileId));
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBoardFileDispatcher: dispatch failed', ['file' => $fileId, 'error' => $e->getMessage()]);
        }
    }

    /** Whether the board has yet to read this file. */
    public static function isDue(ProjectFile $row): bool
    {
        return ProjectFile::ORIGIN_MADE !== $row->getOrigin() && null === $row->getBoardRead();
    }
}
