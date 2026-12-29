<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/** A calendar file no date is taken from. The message is for the log; the page words the reason itself. */
final class CalendarFileRefused extends \RuntimeException
{
    public function __construct(public readonly CalendarFileRefusal $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
