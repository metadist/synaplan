<?php

declare(strict_types=1);

namespace App\Service\Project\Status;

use App\Entity\Project;
use App\Repository\ProjectItemRepository;

/**
 * What the top of a project's Overview shows: the written status, when it
 * was written, and how many of the tasks the person sees are done. One
 * count query, whatever the size of the project.
 */
final readonly class ProjectStatusView
{
    public function __construct(private ProjectItemRepository $items)
    {
    }

    /**
     * @return array{statusText: ?string, statusAt: ?string, done: int, total: int}
     */
    public function of(Project $project, int $viewerId): array
    {
        return [
            'statusText' => $project->getStatusText(),
            'statusAt' => $project->getStatusAt()?->format(\DATE_ATOM),
            ...$this->items->taskCounts((int) $project->getId(), $viewerId),
        ];
    }
}
