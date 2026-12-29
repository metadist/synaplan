<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * How many tokens the calls of a run may hold, and how much of them the model
 * thinks ({@see ChatRunThinkingLevel}). `window` is the model's
 * context window, for the compaction. `maxOutput` is the most one call may
 * write, thinking included: the smaller of the model's own ceiling and the
 * plan's. Null leaves it to the provider's default.
 *
 * @phpstan-import-type Options from ChatRunThinkingLevel
 */
final readonly class ChatRunTokenLimits
{
    /**
     * @param Options $thinking
     */
    public function __construct(
        public ?int $window = null,
        public ?int $maxOutput = null,
        public array $thinking = [],
    ) {
    }
}
