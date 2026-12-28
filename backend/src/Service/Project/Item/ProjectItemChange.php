<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\ProjectItem;

/**
 * One change an item has taken in memory: what its log row says, and what
 * else has to move with it.
 */
final readonly class ProjectItemChange
{
    /**
     * @param string               $action   a `ProjectItemLog::ACTION_*`
     * @param array<string, mixed> $before   {@see ProjectItemSnapshot::of()} from before the change
     * @param int|null             $stage    of the proposal it answers, null for a change made by hand
     */
    public function __construct(
        public ProjectItem $item,
        public string $action,
        public array $before,
        public ?\DateTimeImmutable $oldStart,
        public ?int $stage = null,
    ) {
    }
}
