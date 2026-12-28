<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\ProjectItem;

/** One part of the items of a project, in board order. */
final readonly class ProjectItemPart
{
    /**
     * @param list<ProjectItem> $items
     * @param string|null       $next     what the part after this one is asked for with; null when this is the last
     * @param bool              $openLeft whether something still ahead is in a part to come
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public bool $openLeft,
    ) {
    }
}
