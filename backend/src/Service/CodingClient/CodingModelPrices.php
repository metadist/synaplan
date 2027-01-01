<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Service\Billing\ProviderFee;
use App\Service\RateLimitService;
use App\Service\Usage\CachePriceResolver;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\TokenRates;
use Symfony\Component\Clock\ClockInterface;

/**
 * What a million tokens of a model take from a person's budget: the price of
 * the provider that is in force now, the fee the installation pays on top of
 * it, and the markup.
 *
 * A coding client works out what it shows from these prices. Synaplan's own
 * count is the one that holds, and the two can differ: a client is not told
 * how many tokens were written to a provider's cache, which some charge more
 * for, and OpenRouter names the amount of each request itself. The higher
 * price some providers take above a size cannot be told either: the format
 * has a field for it, and both clients drop it from a configuration. There
 * the working window ends early ({@see CodingModelLimits}).
 */
final readonly class CodingModelPrices
{
    private const MILLION = 1_000_000;

    public function __construct(
        private CostCalculationService $costs,
        private RateLimitService $rateLimits,
        private ProviderFee $fees,
        private CachePriceResolver $cachePrices,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The `cost` of a model in a Kilo Code or OpenCode configuration, for a
     * million tokens. The prices are the ones billing takes right now: one an
     * administrator or a price sync entered later wins over the row of the
     * model, one announced for a date counts from that date on, and a model
     * may be priced per thousand tokens.
     *
     * @return array{input: float, output: float, cache_read: float}|null null when the model is not priced by tokens, or nobody knows its price
     */
    public function of(Model $model): ?array
    {
        $price = $this->costs->getPriceSnapshot($model, $this->clock->now()->getTimestamp());
        $priceIn = (float) $price['price_in'];
        $priceOut = (float) $price['price_out'];
        $input = TokenRates::perToken($priceIn, $price['in_unit']);
        $output = TokenRates::perToken($priceOut, $price['out_unit']);
        $isKnown = $model->isPriceKnown() || $priceIn > 0.0 || $priceOut > 0.0;
        if (null === $input || null === $output || !$isKnown) {
            return null;
        }
        $cached = null !== $price['cache_price_in']
            ? TokenRates::cacheReadPerToken((float) $price['cache_price_in'])
            : $input * $this->cachePrices->cacheReadDiscount(ModelCatalog::normalizeProvider($model->getService()));
        $factor = (1.0 + $this->fees->percent($model->getService()) / 100.0) * (1.0 + $this->rateLimits->getMarkupPercent() / 100.0);
        $factor *= self::MILLION;

        return [
            'input' => round($input * $factor, 6),
            'output' => round($output * $factor, 6),
            'cache_read' => round($cached * $factor, 6),
        ];
    }
}
