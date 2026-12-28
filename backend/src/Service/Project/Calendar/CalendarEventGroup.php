<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/**
 * Everything a calendar file says under one UID. What of it becomes a
 * proposal depends on what the project holds already.
 */
final readonly class CalendarEventGroup
{
    /**
     * @param CalendarEvent|null       $whole      the event, or the series as one date when the board can hold its rule
     * @param CalendarEvent|null       $next       the next date of a series, with its exceptions applied; null when none is left
     * @param list<CalendarEvent>      $moved      the occurrences the file changes one by one, coming and past
     * @param list<\DateTimeImmutable> $excluded   the original starts the series leaves out
     * @param bool                     $exceptions whether the series leaves out or changes any of its dates
     */
    public function __construct(
        public string $uid,
        public ?CalendarEvent $whole,
        public ?CalendarEvent $next,
        public array $moved,
        public array $excluded,
        public bool $exceptions = false,
    ) {
    }
}
