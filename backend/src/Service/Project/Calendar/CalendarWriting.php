<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;
use App\Service\Project\Item\ProjectItemRoom;

/** What stays the same while the events of one file are written. */
final readonly class CalendarWriting
{
    /**
     * @param array<int, int>                $versions how often the time of each date changed, by its id
     * @param \ArrayObject<int, ProjectItem> $added    the dates the file brought, to be stored together
     */
    public function __construct(
        public int $projectId,
        public int $userId,
        public int $fileId,
        public \DateTimeZone $zone,
        public string $locale,
        public ProjectItemRoom $room,
        public CalendarItemMatches $matches,
        public CalendarProposalPlan $plan,
        public array $versions,
        public \ArrayObject $added = new \ArrayObject(),
    ) {
    }
}
