<?php

declare(strict_types=1);

namespace App\Service\Guard;

/**
 * One sender's hit count in the last 24 hours, and the reply variant they
 * got last (null before the first reply).
 */
final readonly class StrikeState
{
    public function __construct(
        public int $count,
        public ?int $lastVariant,
    ) {
    }
}
