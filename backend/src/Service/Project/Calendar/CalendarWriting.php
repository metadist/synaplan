<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;
use App\Service\Project\Item\ProjectItemRoom;
use App\Service\Project\Sharing\ProjectPlace;

/** What stays the same while the events of one file are written. */
final readonly class CalendarWriting
{
    /** @var \ArrayObject<int, ProjectItem> the dates the file brought, to be stored together */
    public \ArrayObject $added;

    public function __construct(
        public int $projectId,
        public int $userId,
        public int $fileId,
        public \DateTimeZone $zone,
        public string $locale,
        public ProjectItemRoom $room,
        public CalendarItemMatches $matches,
        public CalendarProposalPlan $plan,
        public CalendarVersions $versions,
        public ProjectPlace $place,
    ) {
        $this->added = new \ArrayObject();
    }
}
