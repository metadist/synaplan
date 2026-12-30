<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Project;
use App\Model\ProjectFileViewer;

/**
 * Which files of a project a person sees. The owner sees the whole folder, a
 * file without a project row too; everybody else only what has a row that
 * shows it to them, so a file nothing is known about stays hidden (§0 #99).
 */
final readonly class ProjectFileSight
{
    public function __construct(private ProjectMembers $members)
    {
    }

    /**
     * @param int $userId the person, or {@see ProjectFileViewer::EVERYBODY} for a text all of them read
     *
     * @return ProjectFileViewer|null null for the whole folder
     */
    public function of(Project $project, int $userId): ?ProjectFileViewer
    {
        if ($userId === $project->getUserId()
            // A project nobody was invited to has one reader, whoever writes in one of its chats.
            || (ProjectFileViewer::EVERYBODY === $userId && !$this->members->isShared($project))) {
            return null;
        }

        return new ProjectFileViewer((int) $project->getId(), $userId);
    }
}
