<?php

declare(strict_types=1);

namespace App\Service\Usage;

/**
 * The price of one input token, one output token and one cached input token,
 * from a price snapshot.
 *
 * A unit that counts characters, images, seconds or requests prices no
 * token. Tokens used on such a side are not billed, and the side is listed
 * in {@see $refused}: the caller logs the row and stores it as "price
 * unknown". A side without a price or without tokens is never refused,
 * because there is nothing to bill on it.
 *
 * The cache-read price is not converted with the input unit. Every place
 * that writes one (`cache_read_price_per_1M` on the model, the price history,
 * the long-context tiers) writes it per million tokens.
 */
final readonly class TokenRates
{
    public const INPUT = 'in';
    public const OUTPUT = 'out';

    private const TOKENS_PER_CACHE_READ_PRICE = 1_000_000;

    /** The share of the input price a stored row is taken to have paid for cached tokens when it names no cache-read price. */
    private const STORED_CACHE_SHARE = 0.5;

    /**
     * @param float|null                     $cacheRead the row's own price of one cached input token; null when the row has none
     *                                                  and the caller derives it from {@see $input}
     * @param list<self::INPUT|self::OUTPUT> $refused   the sides whose tokens are not billed
     */
    private function __construct(
        public float $input,
        public float $output,
        public ?float $cacheRead,
        public array $refused,
    ) {
    }

    /**
     * @param array{price_in: string, price_out: string, in_unit: string, out_unit: string, cache_price_in: string|null} $prices              a price snapshot
     * @param int                                                                                                        $promptTokens        all input tokens, cached ones included
     * @param int                                                                                                        $cacheCreationTokens tokens written to the cache; they pay a multiple of the input rate
     */
    public static function of(array $prices, int $promptTokens, int $completionTokens, int $cachedTokens, int $cacheCreationTokens): self
    {
        $priceIn = (float) $prices['price_in'];
        $priceOut = (float) $prices['price_out'];
        $input = self::perToken($priceIn, $prices['in_unit']);
        $output = self::perToken($priceOut, $prices['out_unit']);
        $cacheRead = null !== $prices['cache_price_in']
            ? self::cacheReadPerToken((float) $prices['cache_price_in'])
            : null;

        // Cached tokens with a price of their own do not need the input rate.
        $inputRateUsed = $promptTokens > $cachedTokens
            || $cacheCreationTokens > 0
            || (null === $cacheRead && $cachedTokens > 0);

        $refused = [];
        if (null === $input && $priceIn > 0.0 && $inputRateUsed) {
            $refused[] = self::INPUT;
        }
        if (null === $output && $priceOut > 0.0 && $completionTokens > 0) {
            $refused[] = self::OUTPUT;
        }

        return new self($input ?? 0.0, $output ?? 0.0, $cacheRead, $refused);
    }

    /**
     * The price of one cached input token from a stored cache-read price,
     * which is per million tokens whatever the row's input unit is.
     */
    public static function cacheReadPerToken(float $cacheReadPrice): float
    {
        return $cacheReadPrice / self::TOKENS_PER_CACHE_READ_PRICE;
    }

    /**
     * What cached tokens saved against the full input price, from the price
     * snapshot stored with a usage row. It reads the units the way billing
     * does. Nothing when the input unit counts no tokens: there is no token
     * price the cache could have saved on.
     *
     * A snapshot without a cache-read price of its own is counted at
     * {@see STORED_CACHE_SHARE} of the input price.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function savedByCache(array $snapshot, int $cachedTokens): float
    {
        $priceIn = is_numeric($snapshot['price_in'] ?? null) ? (float) $snapshot['price_in'] : 0.0;
        $inUnit = \is_string($snapshot['in_unit'] ?? null) ? $snapshot['in_unit'] : 'per1M';
        $inputRate = self::perToken($priceIn, $inUnit);
        if (null === $inputRate || $priceIn <= 0.0 || $cachedTokens <= 0) {
            return 0.0;
        }

        $fullCost = $cachedTokens * $inputRate;
        $actualCost = is_numeric($snapshot['cache_price_in'] ?? null)
            ? $cachedTokens * self::cacheReadPerToken((float) $snapshot['cache_price_in'])
            : $fullCost * self::STORED_CACHE_SHARE;

        return max(0.0, $fullCost - $actualCost);
    }

    /**
     * Null when the unit does not count tokens.
     */
    public static function perToken(float $price, string $unit): ?float
    {
        return match (strtolower($unit)) {
            'per1m', 'per1mtokens' => $price / 1_000_000,
            'per1k', 'per1000' => $price / 1_000,
            'per1' => $price,
            default => null,
        };
    }
}
