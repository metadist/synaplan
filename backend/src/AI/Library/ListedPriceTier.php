<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * A long-context price: above `thresholdTokens` prompt tokens the whole call
 * is billed at these prices (OpenRouter `pricing.overrides[0]`). USD per
 * million tokens.
 */
final readonly class ListedPriceTier
{
    public function __construct(
        public int $thresholdTokens,
        public float $priceInAbove,
        public float $priceOutAbove,
        public ?float $cachePriceInAbove = null,
    ) {
    }
}
