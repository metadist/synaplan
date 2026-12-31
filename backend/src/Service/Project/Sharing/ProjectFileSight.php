<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Project;
use App\Model\ProjectFileViewer;

/**
 * Which files of a project a person sees: what is for everybody, and what
 * they added themselves. The owner does not see what a member keeps private
 * either. A file nothing is known about stays hidden, but for the owner when
 * it lies in their own account (§0 #99).
 */
final readonly class ProjectFileSight
{
    public function __construct(private ProjectMembers $members)
    {
    }

    /**
     * @param int $userId the person, or {@see ProjectFileViewer::EVERYBODY} for a text all of them read
     *
     * @return ProjectFileViewer|null null for the whole folder: nobody was invited, so the owner is the one reader
     */
    public function of(Project $project, int $userId): ?ProjectFileViewer
    {
        // A project nobody was invited to has one reader, whoever writes in one of its chats.
        if (\in_array($userId, [$project->getUserId(), ProjectFileViewer::EVERYBODY], true) && !$this->members->isShared($project)) {
            return null;
        }

        return $this->viewer($project, $userId);
    }

    /** {@see of()} where a query always names who reads. */
    public function viewer(Project $project, int $userId): ProjectFileViewer
    {
        return new ProjectFileViewer((int) $project->getId(), $userId, $project->getUserId(), [$project->getUserId(), ...$this->members->idsOf($project)]);
    }
}
