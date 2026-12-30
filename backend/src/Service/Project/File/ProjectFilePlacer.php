<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Model\ProjectFileViewer;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Service\Project\Sharing\ProjectPrivacy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Puts read files into their groups. The files of one project are placed
 * under one lock, never by two workers at once, so nobody invents two names
 * for the same thing. The first unit of a drop takes every read file the
 * same person added and that still waits, and places them in one call
 * ({@see ProjectDropSorter}); the units of the other files then find their
 * row placed. A file on its own goes through {@see ProjectFileSorter}. A row
 * a person placed while the file waited or while the call ran is left alone.
 *
 * Only files of one person share a call: what one file says can then reach
 * no file of somebody else.
 */
final readonly class ProjectFilePlacer
{
    private const LOCK_PREFIX = 'project-file-sort-';
    /** Longer than the longest answer of a provider (600 s), so the lock never ends under a running call. */
    private const LOCK_SECONDS = 900;
    private const UNPLACED_SCANNED = 200;

    public function __construct(
        private ProjectFileSorter $sorter,
        private ProjectDropSorter $drops,
        private ProjectFileRepository $rows,
        private FileRepository $files,
        private LockFactory $locks,
        private EntityManagerInterface $em,
        private ProjectPrivacy $privacy,
    ) {
    }

    public function place(Project $project, File $file, ProjectFile $row, User $user): void
    {
        $projectId = (int) $project->getId();
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$projectId, self::LOCK_SECONDS);
        $lock->acquire(true);
        try {
            $this->em->refresh($row);
            if (!self::waits($row)) {
                return;
            }
            $viewer = $this->viewerFor($project, $row);
            $drop = [[$file, $row], ...$this->others($project, $file, $row)];
            $context = new ProjectSortContext(
                $project->getName(),
                $user->getLocale(),
                $this->rows->groupsInProject($projectId, $viewer),
                $this->rows->otherFilesInFolder(
                    $projectId,
                    $project->getUserId(),
                    $project->getGroupKey(),
                    array_map(static fn (array $pair): int => (int) $pair[0]->getId(), $drop),
                    ProjectSortContext::FILES_LISTED,
                    $viewer,
                ),
            );
            $replies = 1 === \count($drop)
                ? [$this->sorter->decide($user, $file->getFileName(), $file->getFileType(), $file->getFileText(), $context)]
                : $this->drops->decide($user, array_map(
                    static fn (array $pair): array => ['name' => $pair[0]->getFileName(), 'kind' => $pair[0]->getFileType(), 'text' => $pair[0]->getFileText()],
                    $drop,
                ), $context);
            // A group a person renamed or emptied while the call ran is not brought back.
            $gone = array_diff($context->groups, $this->rows->groupsInProject($projectId, $viewer));
            foreach ($drop as $i => [, $placed]) {
                $reply = $replies[$i] ?? ProjectSortReply::none();
                if ((null === $reply->group && null === $reply->summary) || \in_array($reply->group, $gone, true)) {
                    continue;
                }
                // The call took its time: a person may have placed the row meanwhile.
                $this->em->refresh($placed);
                if (ProjectFile::BY_AI === $placed->getGroupBy() && null === $placed->getGroup()) {
                    $placed->sortByAi($reply->group, $reply->summary);
                }
            }
            $this->em->flush();
        } finally {
            $lock->release();
        }
    }

    /**
     * What the call is told of the project: the group and the summary it
     * writes are read by everybody who sees the file.
     */
    private function viewerFor(Project $project, ProjectFile $row): ?ProjectFileViewer
    {
        if (!$this->privacy->isShared($project)) {
            return null;
        }

        return new ProjectFileViewer((int) $project->getId(), ProjectFile::VISIBILITY_PROJECT === $row->getVisibility() ? ProjectFileViewer::EVERYBODY : $row->getAddedBy());
    }

    /**
     * The other read files the same person added that wait for the sorter,
     * the oldest first.
     *
     * @return list<array{0: File, 1: ProjectFile}>
     */
    private function others(Project $project, File $file, ProjectFile $row): array
    {
        $waiting = [];
        foreach ($this->rows->unplacedBy((int) $project->getId(), $row->getAddedBy(), self::UNPLACED_SCANNED) as $other) {
            if ($other->getFileId() !== (int) $file->getId() && $other->getVisibility() === $row->getVisibility() && self::waits($other)) {
                $waiting[$other->getFileId()] = $other;
            }
        }
        $files = [];
        foreach ($this->files->findByUserAndIds($project->getUserId(), array_keys($waiting)) as $otherFile) {
            $files[(int) $otherFile->getId()] = $otherFile;
        }
        $out = [];
        foreach ($waiting as $fileId => $other) {
            if (\count($out) >= ProjectDropSorter::FILES_PER_CALL - 1) {
                break;
            }
            $otherFile = $files[$fileId] ?? null;
            if ($otherFile instanceof File
                && $otherFile->getUserId() === $project->getUserId()
                && $otherFile->getGroupKey() === $project->getGroupKey()
                && File::VECTOR_STATE_VECTORIZED === $otherFile->getVectorState()
            ) {
                $out[] = [$otherFile, $other];
            }
        }

        return $out;
    }

    /**
     * Handed to the sorter, and neither a person nor the sorter has placed
     * it since. How long ago does not count: a unit clears the mark when it
     * ends, so a mark means a unit is still to come, however long the queue
     * or the calls before it took. The ten minutes of
     * {@see ProjectSourcePresenter::SORT_STALE_SECONDS} only end the asking
     * of the list.
     */
    private static function waits(ProjectFile $row): bool
    {
        return ProjectFile::BY_AI === $row->getGroupBy()
            && null === $row->getGroup()
            && null === $row->getParentFileId()
            && null !== $row->getReadQueuedAt();
    }
}
