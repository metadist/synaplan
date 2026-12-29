<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Repository\ProjectItemRepository;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsConfig;

/**
 * The number of items an operator lets one project hold
 * (`PROJECTS.MAX_ITEMS`). A project has no limit unless one is set
 * (§0 #219), and then its items are not even counted.
 */
final readonly class ProjectItemLimit
{
    public function __construct(
        private ProjectItemRepository $items,
        private ProjectsConfig $config,
    ) {
    }

    public function room(int $projectId): ProjectItemRoom
    {
        $max = $this->config->maxItems();

        return new ProjectItemRoom(null === $max ? null : $max - $this->items->countOnBoard($projectId));
    }

    /**
     * Refuses when the project cannot take this many more items.
     *
     * @throws ProjectException 422 with the reason `project_full`
     */
    public function assertRoom(int $projectId, int $more): void
    {
        $max = $this->config->maxItems();
        if (null !== $max && $this->items->countOnBoard($projectId) + $more > $max) {
            throw ProjectException::projectFull($max);
        }
    }
}
