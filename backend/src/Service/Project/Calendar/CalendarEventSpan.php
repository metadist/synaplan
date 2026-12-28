<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/**
 * When an event is: moments in UTC, an all-day time at midnight UTC of its
 * day, the end of an all-day event its last day, as the board keeps them.
 */
final readonly class CalendarEventSpan
{
    /**
     * @param bool $over      whether it lies in the past; a whole series only when no date of it is left
     * @param bool $zoneKnown false when the file names a time zone nobody knows, so its time was read in the project's
     */
    public function __construct(
        public ?\DateTimeImmutable $startAt,
        public ?\DateTimeImmutable $endAt,
        public bool $allDay,
        public bool $over,
        public bool $zoneKnown = true,
    ) {
    }

    public function over(bool $over): self
    {
        return new self($this->startAt, $this->endAt, $this->allDay, $over, $this->zoneKnown);
    }
}
