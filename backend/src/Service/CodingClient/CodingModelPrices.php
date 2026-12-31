<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Model\ScheduledPriceSteps;
use App\Service\Billing\ProviderFee;
use App\Service\RateLimitService;
use App\Service\Usage\CachePriceResolver;
use App\Service\Usage\LongContextTier;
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
 * for, and OpenRouter names the amount of each request itself.
 */
final readonly class CodingModelPrices
{
    private const MILLION = 1_000_000;

    /** The one size from which the clients can be told another price. */
    private const CLIENT_THRESHOLD = 200_000;

    public function __construct(
        private RateLimitService $rateLimits,
        private ProviderFee $fees,
        private CachePriceResolver $cachePrices,
        private ClockInterface $clock,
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
        $price = $this->perMillion($model);
        if (null === $price) {
            return null;
        }

        $factor = (1.0 + $this->fees->percent($model->getService()) / 100.0) * (1.0 + $this->rateLimits->getMarkupPercent() / 100.0);
        $rates = static fn (float $input, float $output, float $cached): array => [
            'input' => round($input * $factor, 6),
            'output' => round($output * $factor, 6),
            'cache_read' => round($cached * $factor, 6),
        ];
        $cost = $rates($price['input'], $price['output'], $price['cached']);

        $above = LongContextTier::rates($model->getProviderId(), self::CLIENT_THRESHOLD + 1);
        if ([] !== $above && [] === LongContextTier::rates($model->getProviderId(), self::CLIENT_THRESHOLD)) {
            $cost['context_over_200k'] = $rates((float) $above['price_in'], (float) $above['price_out'], (float) ($above['cache_price_in'] ?? $price['cached']));
        }

        return $cost;
    }

    /**
     * The provider's price of a million tokens, as billing reads it: a price
     * announced for a date counts from that date on, whatever the stored row
     * says, and a row may be priced per thousand tokens.
     *
     * @return array{input: float, output: float, cached: float}|null null when the model is not priced by tokens, or nobody knows its price
     */
    public function perMillion(Model $model): ?array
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

        return [
            'input' => $input * self::MILLION,
            'output' => $output * self::MILLION,
            'cached' => $price['cacheRead'] ?? $input * self::MILLION * $this->cachePrices->cacheReadDiscount(ModelCatalog::normalizeProvider($model->getService())),
        ];
    }
}
