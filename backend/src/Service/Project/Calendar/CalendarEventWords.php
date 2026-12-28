<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/** What an event says beside its time: plain text, cut to the lengths of the board. */
final readonly class CalendarEventWords
{
    public function __construct(public string $title, public ?string $detail, public ?string $place)
    {
    }
}
