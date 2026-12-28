<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/**
 * The work one calendar file may ask for, counted in steps. Its series and
 * the clocks of the time zones it describes share them: a file from outside
 * may repeat every second or describe a zone in thousands of parts, and
 * reading it costs a bounded amount of work whatever it says.
 */
final class CalendarFileSteps
{
    /** Ten years of 136 daily series. */
    public const PER_FILE = 500_000;

    /** Looking through a month or a year costs this many times what a day or a week costs. */
    public const OF_A_MONTH = 10;

    public function __construct(private int $left = self::PER_FILE)
    {
    }

    /**
     * @throws CalendarFileRefused when the file has no steps left
     */
    public function take(int $steps = 1): void
    {
        $this->left -= $steps;
        if ($this->left < 0) {
            throw new CalendarFileRefused(CalendarFileRefusal::TooMany, 'the file takes too many steps to read');
        }
    }
}
