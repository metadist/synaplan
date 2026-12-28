<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;

/** What one event of a calendar file asks of the project: a new date, or a change to the one it holds. */
final readonly class CalendarProposal
{
    /**
     * @param ProjectItem|null        $item     the date that stands for the event already
     * @param \DateTimeImmutable|null $replaces the start of the day of a series on the board that this date takes the place of
     */
    public function __construct(
        public CalendarEvent $event,
        public ?ProjectItem $item = null,
        public ?\DateTimeImmutable $replaces = null,
    ) {
    }
}
