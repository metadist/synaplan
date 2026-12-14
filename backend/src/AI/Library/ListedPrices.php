<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * What a listed model or host costs, in USD per million tokens. A source that
 * publishes no input or output price is never listed (02 §2.2), so both are
 * always known here.
 */
final readonly class ListedPrices
{
    public function __construct(
        public float $in,
        public float $out,
        public ?float $cacheRead = null,
        /** Cache write price divided by the input price, when both are listed. */
        public ?float $cacheWriteMultiplier = null,
        public ?ListedPriceTier $tier = null,
    ) {
    }

    public function isFree(): bool
    {
        return 0.0 === $this->in && 0.0 === $this->out;
    }

    /**
     * Cache write over input, or null when either price is missing or the
     * input is free (no ratio to state).
     */
    public static function writeMultiplier(?float $cacheWrite, float $in): ?float
    {
        if (null === $cacheWrite || $in <= 0.0) {
            return null;
        }

        return round($cacheWrite / $in, 4);
    }
}
