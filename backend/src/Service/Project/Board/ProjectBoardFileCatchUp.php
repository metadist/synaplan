<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Model\ProjectFileViewer;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\UserRepository;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectFileSight;
use App\Service\RateLimitService;
use Symfony\Component\Lock\LockFactory;

/**
 * When a project is opened: queues every indexed file its board has not
 * read, so a project from before the board was on catches up, and says how
 * many files are still under way and what they wait for.
 *
 * It can be asked at any time and any number of times. A file that is
 * queued is not queued again, unless what it waited for is there again:
 * then it does not sit out the rest of its pause.
 */
final readonly class ProjectBoardFileCatchUp
{
    /** Longer than the longest pause between two tries: a mark this old belongs to a message that got lost. */
    private const LOST_AFTER_SECONDS = 12 * 3600;
    private const LOCK_PREFIX = 'project-board-catch-up-';
    private const LOCK_SECONDS = 60;

    public function __construct(
        private ProjectFileRepository $rows,
        private FileRepository $files,
        private UserRepository $users,
        private ProjectFileRows $recorder,
        private ProjectsAccess $access,
        private RateLimitService $rates,
        private ProjectBoardFileWriter $writer,
        private ProjectBoardFileDispatcher $queue,
        private LockFactory $locks,
        private ProjectFileSight $sight,
    ) {
    }

    /**
     * @param int $userId who opened the project; the numbers are about the files they see. A file without a row counts when it lies in the account of the owner
     *
     * @return array{reading: int, waiting: int, waitsFor: string|null}
     */
    public function opened(Project $project, int $userId): array
    {
        // Two open tabs ask at the same moment: one of them queues, both get the numbers.
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$project->getId(), self::LOCK_SECONDS);
        $mayQueue = $lock->acquire();
        try {
            $due = $this->due($project, $mayQueue);
            if ($mayQueue) {
                $next = $this->toQueue($project, $due);
                if ([] !== $next) {
                    $this->queue->queue($next);
                }
            }
        } finally {
            if ($mayQueue) {
                $lock->release();
            }
        }

        $viewer = $this->sight->of($project, $userId);

        return self::numbers(array_values(array_filter($due, static fn (ProjectFile $row): bool => null === $viewer || $row->isSeenBy($userId))), $userId);
    }

    /**
     * @return list<ProjectFile> the newest file first
     */
    private function due(Project $project, bool $mayRecord): array
    {
        $projectId = (int) $project->getId();
        $rows = $this->rows->byFileInProject($projectId);
        if (!$this->access->allowsBoardOwner($project->getUserId())) {
            return [];
        }
        $accounts = $this->sight->viewer($project, ProjectFileViewer::EVERYBODY)->accounts;
        $due = [];
        foreach ($this->rows->indexedInFolder($accounts, $project->getGroupKey()) as $fileId) {
            $row = $rows[$fileId] ?? null;
            if (null === $row && $mayRecord) {
                $file = $this->files->find($fileId);
                $row = $file instanceof File && $file->getUserId() === $project->getUserId() ? $this->recorder->record($project, $file, $project->getUserId()) : null;
            }
            if (null !== $row && ProjectBoardFileDispatcher::isDue($row)) {
                $due[] = $row;
            }
        }

        return $due;
    }

    /**
     * @param list<ProjectFile> $due
     *
     * @return list<ProjectFile>
     */
    private function toQueue(Project $project, array $due): array
    {
        $lost = time() - self::LOST_AFTER_SECONDS;
        $room = null;
        $budget = [];
        $next = [];
        foreach ($due as $row) {
            $queuedAt = $row->getBoardQueuedAt();
            $go = null === $queuedAt || $queuedAt < $lost || match ($row->getBoardWaitsFor()) {
                ProjectBoardFileReading::Full->value => $room ??= $this->writer->hasRoom((int) $project->getId()),
                ProjectBoardFileReading::NoBudget->value => $budget[$row->getAddedBy()] ??= $this->hasBudget($row->getAddedBy()),
                default => false,
            };
            if ($go) {
                $next[] = $row;
            }
        }

        return $next;
    }

    private function hasBudget(int $userId): bool
    {
        $user = $this->users->find($userId);

        return null !== $user && $this->rates->checkCostBudget($user)['allowed'];
    }

    /**
     * The used-up budget of somebody else is not named: the person can do
     * nothing about it, and it is not theirs to know.
     *
     * @param list<ProjectFile> $due
     *
     * @return array{reading: int, waiting: int, waitsFor: string|null}
     */
    private static function numbers(array $due, int $userId): array
    {
        $by = [];
        foreach ($due as $row) {
            if (null !== $why = $row->getBoardWaitsFor()) {
                if (ProjectBoardFileReading::NoBudget->value === $why && $userId !== $row->getAddedBy()) {
                    $why = ProjectBoardFileReading::NoAnswer->value;
                }
                $by[$why] = ($by[$why] ?? 0) + 1;
            }
        }
        $waiting = array_sum($by);
        // Named is what the person can do something about.
        foreach ([ProjectBoardFileReading::Full, ProjectBoardFileReading::NoBudget, ProjectBoardFileReading::NoAnswer] as $why) {
            if (isset($by[$why->value])) {
                return ['reading' => \count($due) - $waiting, 'waiting' => $waiting, 'waitsFor' => $why->value];
            }
        }

        return ['reading' => \count($due), 'waiting' => 0, 'waitsFor' => null];
    }
}
