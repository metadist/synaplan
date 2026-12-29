<?php

declare(strict_types=1);

namespace App\Service\Iam\Erasure;

use App\Entity\Project;
use App\Entity\ProjectBoardOpens;
use App\Entity\ProjectBrief;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectBoardOpensRepository;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectItemRepository;
use App\Repository\ProjectRepository;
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
        private ProjectFileRepository $files,
        private ProjectBriefRepository $briefs,
        private ProjectBoardOpensRepository $opens,
    ) {
    }

    public function erase(UserErasure $erasure): void
    {
        foreach ($this->projects->findBy(['userId' => $erasure->userId]) as $project) {
            $this->items->deleteByProject((int) $project->getId());
            $this->files->deleteByProject((int) $project->getId());
            $this->briefs->deleteByProject((int) $project->getId());
            $this->opens->deleteByProject((int) $project->getId());
            $this->em->remove($project);
        }
    }

    public static function covers(): array
    {
        return [Project::class, ProjectItem::class, ProjectItemLog::class, ProjectFile::class, ProjectBrief::class, ProjectBoardOpens::class];
    }
}
