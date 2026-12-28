<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/**
 * The calendar file is not where the storage keeps it, or cannot be read
 * there right now. That says nothing about the file, so nothing is said
 * about it: the queue tries again.
 */
final class CalendarFileNotStored extends \RuntimeException
{
}
