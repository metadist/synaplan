<?php

declare(strict_types=1);

namespace App\Service\Widget;

final readonly class DeletedWidgetCleanupResult
{
    /**
     * @param int      $sessions      sessions that were emptied, or whose empty row was removed (in a dry run: that would be)
     * @param int      $failed        sessions and files that could not be deleted; the next hourly run tries them again
     * @param int|null $continueAfter the last session row that was done when the time was up; null when none is left
     */
    public function __construct(
        public int $sessions,
        public int $failed,
        public ?int $continueAfter,
    ) {
    }
}
