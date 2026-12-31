<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ProjectRepository;
use App\Service\Project\File\ProjectFolderFiles;

/**
 * Whether a person reads a file because they are in the project whose folder
 * it lies in, as its owner or a member. The folder itself opens for nobody:
 * each file says who sees it.
 */
final readonly class ProjectFileAccess
{
    public function __construct(
        private ProjectRepository $projects,
        private ProjectFolderFiles $folder,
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
            && $this->members->has($project, (int) $user->getId())
            && $this->folder->isForEverybody($project, $file);
    }
}
