<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Service\Project\ProjectException;
use App\Service\Project\Sharing\ProjectMembers;

/**
 * Whether a file is in a project, and what a person may do with it there. It
 * is in the project while it lies in the project's folder and in the account
 * of somebody who is in the project now: with the person their files are
 * gone, whether or not somebody has cleared up after them yet.
 */
final readonly class ProjectFolderFiles
{
    public function __construct(
        private FileRepository $files,
        private ProjectFileRepository $rows,
        private ProjectMembers $members,
    ) {
    }

    public function holds(Project $project, File $file): bool
    {
        return $file->getGroupKey() === $project->getGroupKey() && $this->members->has($project, $file->getUserId());
    }

    /** {@see holds()} as the database says it now, whatever this process read before. */
    public function holdsNow(Project $project, File $file): bool
    {
        return $this->rows->isInFolder((int) $file->getId(), $file->getUserId(), $project->getGroupKey())
            && $this->members->has($project, $file->getUserId());
    }

    public function find(Project $project, int $fileId): ?File
    {
        $file = $this->files->find($fileId);

        return $file instanceof File && $this->holds($project, $file) ? $file : null;
    }

    public function row(Project $project, File $file): ?ProjectFile
    {
        return $this->rows->findInProject((int) $project->getId(), (int) $file->getId());
    }

    /** For everybody in the project; the person who asks is in it. */
    public function isForEverybody(Project $project, File $file): bool
    {
        return $this->holds($project, $file)
            && ProjectFile::VISIBILITY_PROJECT === $this->rows->visibilityOf((int) $project->getId(), (int) $file->getId());
    }

    /**
     * A file the person may move, remove or read again: every one the owner
     * sees, and a member's own.
     *
     * @throws ProjectException 404 for a file the person does not see, 403 for one of somebody else
     */
    public function toManage(Project $project, int $fileId, int $userId): File
    {
        $file = $this->find($project, $fileId);
        if (null === $file || ($file->getUserId() !== $userId && !$this->isForEverybody($project, $file))) {
            throw ProjectException::notFound('Source');
        }
        if (!self::manages($project, $file->getUserId(), $userId)) {
            throw ProjectException::forbidden('Only who added this file and the owner of the project can do this');
        }

        return $file;
    }

    /** @param int $addedBy whose account the file lies in */
    public static function manages(Project $project, int $addedBy, int $userId): bool
    {
        return \in_array($userId, [$addedBy, $project->getUserId()], true);
    }
}
