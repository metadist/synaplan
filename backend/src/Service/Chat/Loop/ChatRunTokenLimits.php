<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * How many tokens the calls of a run may hold. `window` is the model's
 * context window, for the compaction. `maxOutput` is the most one call may
 * write, thinking included: the smaller of the model's own ceiling and the
 * plan's. Null leaves it to the provider's default.
 */
final readonly class ChatRunTokenLimits
{
    public function __construct(
        public ?int $window = null,
        public ?int $maxOutput = null,
    ) {
    }
}
