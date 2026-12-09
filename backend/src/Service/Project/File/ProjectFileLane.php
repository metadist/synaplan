<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Message\ProcessProjectFile;
use App\Repository\ProjectFileRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Picks the queue for a project file. Project files have two queues of
 * their own, so a drop never holds up a sign-in mail or the search index.
 * The first files a project has waiting go to the fast queue; the rest of
 * a big drop goes to the bulk queue, which a worker reads only when the
 * fast one is empty. A small drop in one project is therefore read before
 * the tail of 150 photos in another.
 */
final readonly class ProjectFileLane
{
    public const FAST = 'async_project_files';
    public const BULK = 'async_project_files_bulk';

    /** How many files of one project may wait in the fast queue. */
    public const FAST_FILES = 10;

    /** A hand-over older than this no longer counts as waiting. */
    public const WAITING_WINDOW_SECONDS = 1800;

    public function __construct(
        private MessageBusInterface $bus,
        private ProjectFileRepository $rows,
    ) {
    }

    /**
     * Hands the files over, in order. The rows are already marked as
     * waiting and stored, so the count includes them.
     *
     * @param list<int> $fileIds
     */
    public function handOver(int $projectId, array $fileIds): void
    {
        if ([] === $fileIds) {
            return;
        }
        $waiting = $this->rows->countWaiting($projectId, time() - self::WAITING_WINDOW_SECONDS);
        $ahead = max(0, $waiting - \count($fileIds));
        foreach ($fileIds as $position => $fileId) {
            $lane = $ahead + $position < self::FAST_FILES ? self::FAST : self::BULK;
            $this->bus->dispatch(new ProcessProjectFile($projectId, $fileId), [new TransportNamesStamp([$lane])]);
        }
    }
}
