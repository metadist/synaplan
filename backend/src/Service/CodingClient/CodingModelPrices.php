<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Model\ScheduledPriceSteps;
use App\Service\Billing\ProviderFee;
use App\Service\RateLimitService;
use App\Service\Usage\CachePriceResolver;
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
        private RateLimitService $rateLimits,
        private ProviderFee $fees,
        private CachePriceResolver $cachePrices,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The `cost` of a model in a Kilo Code or OpenCode configuration, for a
     * million tokens. As in billing, a price announced for a date counts from
     * that date on, whatever the stored row says, and a row may be priced per
     * thousand tokens.
     *
     * @return array{input: float, output: float, cache_read: float}|null null when the model is not priced by tokens, or nobody knows its price
     */
    public function of(Model $model): ?array
    {
        $authored = $model->getJson()['cache_read_price_per_1M'] ?? null;
        $stored = [
            'priceIn' => $model->getPriceIn(),
            'priceOut' => $model->getPriceOut(),
            'cacheRead' => is_numeric($authored) ? (float) $authored : null,
            'inUnit' => $model->getInUnit(),
            'outUnit' => $model->getOutUnit(),
        ];
        $price = ScheduledPriceSteps::priceAt($model->getService(), $model->getProviderId(), $stored, $this->clock->now()) ?? $stored;
        $input = TokenRates::perToken($price['priceIn'], $model->getInUnit());
        $output = TokenRates::perToken($price['priceOut'], $model->getOutUnit());
        if (null === $input || null === $output || !$model->isPriceKnown()) {
            return null;
        }
        $input *= self::MILLION;
        $cached = $price['cacheRead'] ?? $input * $this->cachePrices->cacheReadDiscount(ModelCatalog::normalizeProvider($model->getService()));
        $factor = (1.0 + $this->fees->percent($model->getService()) / 100.0) * (1.0 + $this->rateLimits->getMarkupPercent() / 100.0);

        return [
            'input' => round($input * $factor, 6),
            'output' => round($output * self::MILLION * $factor, 6),
            'cache_read' => round($cached * $factor, 6),
        ];
    }
}
