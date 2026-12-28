<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Model\ProjectItemPlace;
use App\Repository\ProjectItemRepository;
use App\Service\Project\ProjectException;
use Psr\Clock\ClockInterface;

/**
 * The items of a project, handed out in parts, because a project has no
 * limit. What is still ahead comes first: every proposal, every open task
 * and every date that is not over is there before the history of a long
 * project is.
 */
final readonly class ProjectItemList
{
    /** The most items of one part. */
    public const PART = 1000;

    /**
     * A date is over when its last day is over where the reader is. West of
     * UTC that is up to a day and a half after the time stored for it.
     */
    private const SURELY_OVER = '-2 days';

    public function __construct(
        private ProjectItemRepository $items,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string|null $after the `next` of the part before; null for the first part
     */
    public function part(Project $project, int $viewerId, ?string $kind = null, ?string $state = null, bool $waitingOnly = false, ?string $after = null): ProjectItemPart
    {
        if (null !== $kind && !\in_array($kind, ProjectItem::KINDS, true)) {
            throw ProjectException::invalid('kind must be one of: '.implode(', ', ProjectItem::KINDS));
        }
        if (null !== $state && !\in_array($state, ProjectItem::STATES, true)) {
            throw ProjectException::invalid('state must be one of: '.implode(', ', ProjectItem::STATES));
        }
        $place = null === $after ? null : ProjectItemPlace::fromString($after);
        if (null !== $after && null === $place) {
            throw ProjectException::invalid('after must be the next of the part before');
        }
        if ($waitingOnly) {
            [$kind, $state] = [ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN];
        }

        $projectId = (int) $project->getId();
        $over = $this->clock->now()->modify(self::SURELY_OVER);
        // One more than a part holds: whether anything follows, and in which half.
        $places = $this->items->placesVisible($projectId, $viewerId, $kind, $state, $waitingOnly, $over, $place, self::PART + 1);
        $following = $places[self::PART] ?? null;
        $places = \array_slice($places, 0, self::PART);

        return new ProjectItemPart(
            $this->items->visibleByIds($projectId, $viewerId, array_column($places, 'id')),
            null === $following ? null : (string) $places[self::PART - 1],
            ProjectItemPlace::AHEAD === $following?->half,
        );
    }
}
