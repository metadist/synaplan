<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/** Why no date was taken from a calendar file. */
enum CalendarFileRefusal: string
{
    case Unreadable = 'unreadable';
    case TooMany = 'tooMany';
}
