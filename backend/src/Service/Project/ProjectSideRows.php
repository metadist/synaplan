<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Project;
use App\Repository\ProjectBoardOpensRepository;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectLeaverRepository;
use App\Repository\ProjectMemberFeedRepository;
use App\Repository\ShareRepository;
use App\Service\Project\Sharing\ProjectFileRelease;
use App\Service\Project\Sharing\ProjectMembers;

/**
 * What a project leaves in the database beside itself and its items: the
 * rows of its files, its summary, the count of its openings and the
 * calendar subscriptions. They go with the project and with the account.
 */
final readonly class ProjectSideRows
{
    public function __construct(
        private ProjectFileRepository $files,
        private ProjectBriefRepository $briefs,
        private ProjectBoardOpensRepository $opens,
        private ProjectMemberFeedRepository $feeds,
        private ProjectLeaverRepository $others,
        private ShareRepository $shares,
        private ProjectFileRelease $release,
    ) {
    }

    /**
     * Before the project goes: nobody is a member any more, and the chats and files of the members stay with them.
     *
     * @return \Closure(): void what is left to do after the commit
     */
    public function letOthersGo(Project $project): \Closure
    {
        $this->shares->deleteByResource(ProjectMembers::KIND, $project->getUuid());
        $this->others->releaseChats((int) $project->getId());

        return $this->release->filesOf($project);
    }

    public function deleteByProject(int $projectId): void
    {
        $this->files->deleteByProject($projectId);
        $this->briefs->deleteByProject($projectId);
        $this->opens->deleteByProject($projectId);
        $this->feeds->deleteByProject($projectId);
    }
}
