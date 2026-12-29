<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Repository\ProjectBoardOpensRepository;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectMemberFeedRepository;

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
    ) {
    }

    public function deleteByProject(int $projectId): void
    {
        $this->files->deleteByProject($projectId);
        $this->briefs->deleteByProject($projectId);
        $this->opens->deleteByProject($projectId);
        $this->feeds->deleteByProject($projectId);
    }
}
