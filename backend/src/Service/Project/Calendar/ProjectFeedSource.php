<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\Project;
use App\Entity\ProjectMemberFeed;

/** What a valid address opens now: the project, and whose eyes it is read with. */
final readonly class ProjectFeedSource
{
    public function __construct(
        public ProjectMemberFeed $feed,
        public Project $project,
        public \DateTimeZone $zone,
        public \DateTimeImmutable $since,
    ) {
    }
}
