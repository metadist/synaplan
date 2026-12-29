<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * The cost limit before one model call of a run: the reason to stop, if
 * any, and whether the run is close enough to the limit to be told to
 * finish up.
 */
final readonly class ChatRunCostCheck
{
    public function __construct(
        public ?ChatRunEnd $end,
        public bool $nearlyUsed = false,
    ) {
    }
}
