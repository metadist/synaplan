<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Doctrine\ReadCommitted;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Service\Iam\AuditLogWriter;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\ProjectException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Show to everyone": an item from a private chat, shown to the project by
 * the person whose it is. The chat stays private (§0 #99).
 */
final readonly class ProjectItemSharing
{
    public function __construct(
        private ProjectItemService $items,
        private ProjectPrivacy $privacy,
        private ProjectQuestionsInSight $questions,
        private ProjectOpening $opening,
        private AuditLogWriter $audit,
        private EntityManagerInterface $em,
    ) {
    }

    /** @throws ProjectException 404 for an item somebody else keeps to themselves, 422 when nobody else is in the project */
    public function share(Project $project, string $uuid, int $userId): ProjectItem
    {
        $item = $this->items->get($project, $uuid, $userId);
        if (ProjectItem::VISIBILITY_PROJECT === $item->getVisibility()) {
            return $item;
        }
        $this->assertShared($project);
        ReadCommitted::during($this->em->getConnection(), fn (): bool => $this->em->wrapInTransaction(function () use ($project, $item): bool {
            $held = $this->privacy->hold($project);
            $this->assertShared($held);
            $item->setVisibility(ProjectItem::VISIBILITY_PROJECT);
            $this->em->flush();
            $this->questions->keepOnlyWhatEverybodySees((int) $held->getId());

            return true;
        }));
        $this->audit->record($userId, 'project.item.shared', ProjectMembers::KIND, $project->getUuid(), ['item' => $item->getUuid()]);
        $this->opening->writeStatusAnew($project);

        return $item;
    }

    private function assertShared(Project $project): void
    {
        if (!$this->privacy->isShared($project)) {
            throw ProjectException::invalid('Nobody else is in this project yet', ProjectException::NOT_SHARED);
        }
    }
}
