<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/**
 * A calendar file to download: its bytes and the name it is saved under,
 * with a plain ASCII name for clients that need one.
 */
final readonly class ProjectCalendarFile
{
    public function __construct(
        public string $content,
        public string $name,
        public string $asciiName,
    ) {
    }
}
