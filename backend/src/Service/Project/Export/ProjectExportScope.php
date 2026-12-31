<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use App\Entity\Project;
use App\Model\ProjectFileViewer;

/** Which project is exported, for whom, and what of it. */
final readonly class ProjectExportScope
{
    /**
     * @param ProjectFileViewer $files    who exports, and what they see of the files
     * @param string|null       $group    only the files of this group; '' for those without one, null for all
     * @param bool              $hasBoard whether the board is on for the person
     * @param bool              $hasChats whether the person may take chats out of Synaplan
     * @param \DateTimeZone     $zone     the zone the tables and notes name a time in
     */
    public function __construct(
        public Project $project,
        public ProjectFileViewer $files,
        public ?string $group,
        public bool $hasBoard,
        public bool $hasChats,
        public \DateTimeZone $zone,
    ) {
    }

    public function viewerId(): int
    {
        return $this->files->userId;
    }

    public function projectId(): int
    {
        return (int) $this->project->getId();
    }
}
