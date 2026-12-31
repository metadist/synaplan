<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\Project;
use App\Service\File\FileGroupDeletionService;
use App\Service\Project\ProjectException;
use App\Service\Project\Sharing\ProjectFileRelease;

/**
 * Removes a source. One's own file is deleted for good. A file of a member
 * the owner removes only leaves the project and stays in the member's library.
 */
final readonly class ProjectSourceRemoval
{
    public function __construct(
        private ProjectFolderFiles $folder,
        private FileGroupDeletionService $deletion,
        private ProjectFileRelease $release,
    ) {
    }

    /** @throws ProjectException 404 for a file the person does not see, 403 for one of somebody else */
    public function remove(Project $project, int $fileId, int $userId): void
    {
        $file = $this->folder->toManage($project, $fileId, $userId);
        if ($file->getUserId() === $userId) {
            $this->deletion->deleteFile($userId, $file);
        } else {
            $this->release->file($project, $file);
        }
    }
}
