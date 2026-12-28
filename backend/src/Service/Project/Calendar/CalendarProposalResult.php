<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/** What a calendar file changed on the board. */
final readonly class CalendarProposalResult
{
    /**
     * @param list<array{action: string, stage: int, item: string, kind: string}> $changes
     * @param bool                                                                $complete false when the project was full before every date was proposed
     */
    public function __construct(public array $changes, public bool $complete)
    {
    }
}
