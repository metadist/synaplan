<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Model\ProjectItemEvent;

/** One event of a calendar file, with its times and texts read. */
final readonly class CalendarEvent
{
    /**
     * @param string                  $uid        as the file has it
     * @param \DateTimeImmutable|null $occurrence the original start of the one occurrence of a series this is; null for a whole event or series
     * @param string                  $version    written so that a later one sorts after it
     * @param bool                    $fromSeries whether it is the next date of a series that is not taken over as one
     * @param string|null             $organizer  {@see CalendarOrganizer::hash()}
     */
    public function __construct(
        public string $uid,
        public ?\DateTimeImmutable $occurrence,
        public string $version,
        public bool $cancelled,
        public CalendarEventWords $words,
        public CalendarEventSpan $span,
        public ?string $rrule = null,
        public bool $fromSeries = false,
        public ?string $organizer = null,
    ) {
    }

    public function cancelled(): self
    {
        return $this->with(['cancelled' => true]);
    }

    /** @param array<string, mixed> $changes by property */
    public function with(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }

    /** What a date keeps of it. */
    public function asSource(): ProjectItemEvent
    {
        return new ProjectItemEvent($this->uidHash(), $this->occurrence, $this->seenAs(), $this->organizer);
    }

    /** What is remembered of it: its version, and whether that one was the cancellation, which counts as newer than the event it cancels. */
    public function seenAs(): string
    {
        return $this->version.($this->cancelled ? '-C' : '');
    }

    /** How its UID is stored and matched: hashed whatever it looks like, so none can pass for another. */
    public function uidHash(): string
    {
        return hash('sha256', $this->uid);
    }
}
