<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\Project\ProjectsAccess;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads a file of a project for the board, once, after its text is in the
 * index (`03` §17): an offer proposes its cost and its dates. It runs on the
 * budget of the person who added the file.
 *
 * A long file is read whole, part by part. Its row keeps how far the
 * reading came, so a failed call is tried again from there and no part is
 * paid for twice. The same text added again, under any name, is not read
 * again as long as the first file is in the project.
 *
 * The file is looked up by owner and folder of the project, so a stale or
 * forged message reaches nothing else.
 */
final readonly class ProjectBoardFileReader
{
    public function __construct(
        private ProjectRepository $projects,
        private FileRepository $files,
        private ProjectFileRepository $rows,
        private UserRepository $users,
        private ProjectsAccess $access,
        private RateLimitService $rates,
        private ProjectBoardFileSections $sections,
        private ProjectBoardFilePart $part,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param \Closure(): void $alive called after every part, for the lock of the caller
     */
    public function read(int $projectId, int $fileId, \Closure $alive): ProjectBoardFileReading
    {
        $project = $this->projects->find($projectId);
        $file = $this->files->find($fileId);
        $row = $this->rows->findInProject($projectId, $fileId);
        if (!$project instanceof Project || !$file instanceof File || !$row instanceof ProjectFile
            || $file->getUserId() !== $project->getUserId()
            || $file->getGroupKey() !== $project->getGroupKey()
            || File::VECTOR_STATE_VECTORIZED !== $file->getVectorState()
            || !$this->access->allowsBoardOwner($row->getAddedBy())
        ) {
            return ProjectBoardFileReading::Done;
        }
        $user = $this->users->find($row->getAddedBy());
        $text = trim($file->getFileText());
        if (!$user instanceof User) {
            return ProjectBoardFileReading::Done;
        }
        // The one before may have read the same file while this one waited.
        $this->em->refresh($row);
        if (!ProjectBoardFileDispatcher::isDue($row)) {
            return ProjectBoardFileReading::Done;
        }
        $hash = hash('sha256', $text);
        if ('' !== $text && !$this->wasRead($projectId, $hash)) {
            $reading = $this->readParts($project, $user, $file, $row, $text, $alive);
            if (null !== $reading) {
                return $reading;
            }
        }
        $row->finishBoardRead($hash);
        $this->em->flush();

        return ProjectBoardFileReading::Done;
    }

    /**
     * @param \Closure(): void $alive
     *
     * @return ProjectBoardFileReading|null null when every part was read, else why it stopped before the end
     */
    private function readParts(Project $project, User $user, File $file, ProjectFile $row, string $text, \Closure $alive): ?ProjectBoardFileReading
    {
        $parts = $this->sections->of((int) $user->getId(), $text);
        $count = \count($parts);
        for ($read = $row->getBoardParts($count); $read < $count; ++$read) {
            if (!$this->part->hasRoom($project)) {
                return ProjectBoardFileReading::Full;
            }
            if (!$this->rates->checkCostBudget($user)['allowed']) {
                return ProjectBoardFileReading::NoBudget;
            }
            if (!$this->part->read($project, $user, $file, $parts[$read], $read + 1, $count)) {
                return ProjectBoardFileReading::NoAnswer;
            }
            if (!$this->part->hasRoom($project)) {
                // The board filled up in the middle of this part: it is read again when there is room.
                return ProjectBoardFileReading::Full;
            }
            $row->setBoardParts($read + 1, $count);
            $this->em->flush();
            $alive();
            if (!$this->rows->findInProject($row->getProjectId(), $row->getFileId()) instanceof ProjectFile) {
                return ProjectBoardFileReading::Done;
            }
        }

        return null;
    }

    private function wasRead(int $projectId, string $hash): bool
    {
        foreach ($this->rows->byFileInProject($projectId) as $row) {
            if ($row->getBoardRead() === $hash) {
                return true;
            }
        }

        return false;
    }
}
