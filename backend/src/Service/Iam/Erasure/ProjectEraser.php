<?php

declare(strict_types=1);

namespace App\Service\Iam\Erasure;

use App\Entity\Project;
use App\Entity\ProjectBoardOpens;
use App\Entity\ProjectBrief;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\ProjectMemberFeed;
use App\Repository\ProjectItemRepository;
use App\Repository\ProjectLeaverRepository;
use App\Repository\ProjectMemberFeedRepository;
use App\Repository\ProjectRepository;
use App\Repository\ShareRepository;
use App\Service\Project\ProjectSideRows;
use App\Service\Project\Sharing\ProjectMembers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The user's projects, their board items and the rows of their files. The
 * files themselves are ordinary file rows of the account and go with the
 * file eraser, which runs first.
 */
#[AsTaggedItem(priority: 100)]
final readonly class ProjectEraser implements UserDataEraserInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ProjectRepository $projects,
        private ProjectItemRepository $items,
        private ProjectSideRows $sideRows,
        private ProjectMemberFeedRepository $feeds,
        private ProjectLeaverRepository $others,
        private ShareRepository $shares,
    ) {
    }

    public function erase(UserErasure $erasure): void
    {
        foreach ($this->projects->findBy(['userId' => $erasure->userId]) as $project) {
            $this->items->deleteByProject((int) $project->getId());
            $this->sideRows->deleteByProject((int) $project->getId());
            $this->others->releaseChats((int) $project->getId());
            $this->shares->deleteByResource(ProjectMembers::KIND, $project->getUuid());
            $this->em->remove($project);
        }
        // The addresses of this person for projects of others.
        $this->feeds->deleteByUser($erasure->userId);
    }

    public static function covers(): array
    {
        return [Project::class, ProjectItem::class, ProjectItemLog::class, ProjectFile::class, ProjectBrief::class, ProjectBoardOpens::class, ProjectMemberFeed::class];
    }
}
