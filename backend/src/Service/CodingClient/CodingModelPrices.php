<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Entity\Model;
use App\Service\Billing\ProviderFee;
use App\Service\RateLimitService;
use App\Service\Usage\CachePriceResolver;
use App\Service\Usage\LongContextTier;

/**
 * What a million tokens of a model take from a person's budget: the price of
 * the provider, the fee the installation pays on top of it, and the markup.
 * So the sum a coding client shows is the sum Synaplan counts.
 */
final readonly class CodingModelPrices
{
    private const PER_MILLION = 'per1M';

    /** The one size from which the clients can be told another price. */
    private const CLIENT_THRESHOLD = 200_000;

    public function __construct(
        private RateLimitService $rateLimits,
        private ProviderFee $fees,
        private CachePriceResolver $cachePrices,
    ) {
    }

    /**
     * The `cost` of a model in a Kilo Code or OpenCode configuration.
     *
     * A provider may charge more for the whole request once its prompt passes
     * a size. The clients know that for 200,000 tokens. Where the size is
     * another one, the working window ends before it is reached
     * ({@see CodingModelLimits}).
     *
     * @return array{input: float, output: float, cache_read: float, context_over_200k?: array{input: float, output: float, cache_read: float}}|null null when the model is not priced by tokens
     */
    public function of(Model $model): ?array
    {
        if (self::PER_MILLION !== $model->getInUnit() || self::PER_MILLION !== $model->getOutUnit()) {
            return null;
        }

        $factor = (1.0 + $this->fees->percent($model->getService()) / 100.0) * (1.0 + $this->rateLimits->getMarkupPercent() / 100.0);
        $rates = static fn (float $input, float $output, float $cached): array => [
            'input' => round($input * $factor, 6),
            'output' => round($output * $factor, 6),
            'cache_read' => round($cached * $factor, 6),
        ];
        $cached = $this->cachePrices->effectiveCacheReadPer1M($model)['rate'];
        $cost = $rates($model->getPriceIn(), $model->getPriceOut(), $cached);

        $above = LongContextTier::rates($model->getProviderId(), self::CLIENT_THRESHOLD + 1);
        if ([] !== $above && [] === LongContextTier::rates($model->getProviderId(), self::CLIENT_THRESHOLD)) {
            $cost['context_over_200k'] = $rates((float) $above['price_in'], (float) $above['price_out'], (float) ($above['cache_price_in'] ?? $cached));
        }

        return $cost;
    }
}
