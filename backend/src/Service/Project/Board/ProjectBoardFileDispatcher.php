<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Message\ReadProjectFileForBoard;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;
use App\Service\Project\ProjectsAccess;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Queues the reading of a project file for the board, and keeps on the
 * file's row that it is queued and what it waits for. Each hand-over writes
 * a new mark; a message of an older one is dropped, so a file never has two
 * messages that keep coming back.
 *
 * With the board off for the person who added the file nothing is queued. A
 * document the assistant made in a chat is left out: what it says came from
 * that chat, which the board has read already. A failed dispatch is logged
 * and never reaches the file.
 */
final readonly class ProjectBoardFileDispatcher
{
    public function __construct(
        private ProjectsAccess $access,
        private ProjectFileRepository $rows,
        private MessageBusInterface $bus,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private ProjectRepository $projects,
    ) {
    }

    /** The background unit is done with the file: its text is in the index. */
    public function indexed(int $projectId, int $fileId): void
    {
        try {
            $row = $this->rows->findInProject($projectId, $fileId);
            $project = $row instanceof ProjectFile && self::isDue($row) ? $this->projects->findById($projectId) : null;
            if ($row instanceof ProjectFile && $project instanceof Project && $this->access->allowsBoardOwner($project->getUserId())) {
                $this->queue([$row]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBoardFileDispatcher: dispatch failed', ['file' => $fileId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param list<ProjectFile> $rows files that are due
     */
    public function queue(array $rows): void
    {
        $now = time();
        foreach ($rows as $row) {
            $row->setBoardQueued($now);
        }
        $this->em->flush();
        foreach ($rows as $at => $row) {
            try {
                $this->bus->dispatch(new ReadProjectFileForBoard($row->getProjectId(), $row->getFileId(), queuedAt: $now));
            } catch (\Throwable $e) {
                $this->logger->warning('ProjectBoardFileDispatcher: dispatch failed', ['file' => $row->getFileId(), 'error' => $e->getMessage()]);
                // What did not get into the queue is not under way: the next opening of the project tries again.
                foreach (\array_slice($rows, $at) as $left) {
                    $left->setBoardQueued(null);
                }
                $this->em->flush();

                return;
            }
        }
    }

    /**
     * The same file once more after a pause.
     *
     * @param ProjectBoardFileReading|null $waitsFor what the page says it waits for; null says nothing
     */
    public function again(ReadProjectFileForBoard $message, ?ProjectBoardFileReading $waitsFor, int $failures, int $inMs): void
    {
        $now = time();
        $this->mark($message, $now, $waitsFor?->value);
        $this->bus->dispatch(new ReadProjectFileForBoard($message->projectId, $message->fileId, $failures, $now), [new DelayStamp($inMs)]);
    }

    /** Nothing is under way for the file any more; opening the project starts anew. */
    public function giveUp(ReadProjectFileForBoard $message): void
    {
        $this->mark($message, null, null);
    }

    /** Whether the file was queued again after this message. */
    public function isSuperseded(ReadProjectFileForBoard $message): bool
    {
        $row = $this->fresh($message);

        return $row instanceof ProjectFile && ($row->getBoardQueuedAt() ?? 0) > $message->queuedAt;
    }

    /** Whether the board has yet to read this file. */
    public static function isDue(ProjectFile $row): bool
    {
        return ProjectFile::ORIGIN_MADE !== $row->getOrigin() && null === $row->getBoardRead();
    }

    private function mark(ReadProjectFileForBoard $message, ?int $at, ?string $waitsFor): void
    {
        $this->fresh($message)?->setBoardQueued($at, $waitsFor);
        $this->em->flush();
    }

    /** The row as it is now: the page may have queued the file while a worker held it. */
    private function fresh(ReadProjectFileForBoard $message): ?ProjectFile
    {
        $row = $this->rows->findInProject($message->projectId, $message->fileId);
        if ($row instanceof ProjectFile) {
            $this->em->refresh($row);
        }

        return $row;
    }
}
