<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;

/**
 * Whether a person reads a file because they are in the project whose folder
 * it lies in. The folder itself opens for nobody: each file says who sees it.
 */
final readonly class ProjectFileAccess
{
    public function __construct(
        private ProjectRepository $projects,
        private ProjectFileRepository $rows,
        private ProjectMembers $members,
    ) {
    }

    public function reads(User $user, File $file): bool
    {
        $key = (string) $file->getGroupKey();
        if (!str_starts_with($key, Project::GROUP_KEY_PREFIX)) {
            return false;
        }
        $project = $this->projects->findByUuid(substr($key, \strlen(Project::GROUP_KEY_PREFIX)));

        return null !== $project
            && $project->getGroupKey() === $key
            && $file->getUserId() === $project->getUserId()
            && $this->members->isMember($project, (int) $user->getId())
            && ProjectFile::VISIBILITY_PROJECT === $this->rows->visibilityOf((int) $project->getId(), (int) $file->getId());
    }
}
