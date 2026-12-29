<?php

declare(strict_types=1);

namespace App\Service\Usage;

use App\Model\ModelCatalog;

/**
 * The long-context rates of a model, and the prompt they are judged on.
 *
 * A provider bills the whole request at higher rates once the prompt of that
 * one request passes a limit (`ModelCatalog::CONTEXT_PRICING`: 272,000 tokens
 * for the GPT-6 family, 200,000 for Grok, 100,000 for `claude-haiku-5-5`).
 * Input, output and the cached-input rate rise together (#1319).
 *
 * A usage row can hold several requests: the rounds of a gateway tool loop,
 * the calls of a turn summed from the ledger, the nodes of a task. Their
 * prompt tokens added up say nothing about the limit, so such a row names the
 * prompt of its largest request under {@see USAGE_KEY} and the rates are
 * judged on that (#4137). A row without the key is one request.
 *
 * A row has one set of rates. When only some of its requests pass the limit,
 * the whole row is billed at the long-context rates.
 *
 * The limits are read from the current catalog, not from the price history:
 * they change rarely, and the rates that applied are stored on the row.
 */
final class LongContextTier
{
    /** Key of a usage array: the prompt tokens of the largest single request summed into it. */
    public const USAGE_KEY = 'largest_prompt_tokens';

    /** The unit the catalog's long-context rates are in. */
    public const RATE_UNIT = 'per1M';

    /**
     * The prompt the limit is compared with.
     *
     * A value that is missing, not above zero, or larger than the row's own
     * prompt cannot be the prompt of one of its requests: the row is then
     * judged on its prompt tokens, as a row of one request is.
     */
    public static function requestPrompt(int $promptTokens, ?int $largestPromptTokens): int
    {
        if (null === $largestPromptTokens || $largestPromptTokens <= 0 || $largestPromptTokens > $promptTokens) {
            return $promptTokens;
        }

        return $largestPromptTokens;
    }

    /**
     * The largest request of a usage array, or null when it names none.
     *
     * @param array<array-key, mixed> $usage
     */
    public static function largestRequest(array $usage): ?int
    {
        $largest = $usage[self::USAGE_KEY] ?? null;

        return is_numeric($largest) && (int) $largest > 0 ? (int) $largest : null;
    }

    /**
     * The larger of two requests, for a sum that keeps its largest prompt.
     *
     * @param array<array-key, mixed> $usage one summand; its own prompt counts when it names no largest request
     */
    public static function largerOf(int $largestSoFar, array $usage): int
    {
        $prompt = $usage['prompt_tokens'] ?? 0;

        return max($largestSoFar, self::largestRequest($usage) ?? (is_numeric($prompt) ? (int) $prompt : 0));
    }

    /**
     * The long-context rates a request of this size pays, as the fields of a
     * price snapshot they replace. Empty when the model has no such rates or
     * the request stays within its limit.
     *
     * @return array{}|array{price_in: string, price_out: string, cache_price_in?: string}
     */
    public static function rates(string $providerId, int $requestPromptTokens): array
    {
        $tier = ModelCatalog::contextPricing($providerId);
        if (null === $tier || $requestPromptTokens <= $tier['threshold_tokens']) {
            return [];
        }

        $rates = [
            'price_in' => number_format($tier['price_in_above'], 8, '.', ''),
            'price_out' => number_format($tier['price_out_above'], 8, '.', ''),
        ];
        if (isset($tier['cache_price_in_above'])) {
            $rates['cache_price_in'] = number_format($tier['cache_price_in_above'], 8, '.', '');
        }

        return $rates;
    }

    /**
     * The same for a row with these prices: the long-context rates and the
     * unit they are in. The rates are per million tokens whatever the unit
     * of the row, so a row an operator priced per thousand or per token
     * changes its unit with them; read with its own unit, a rate would be
     * billed a thousand or a million times over. A unit that counts no
     * tokens stays as it is, so such a row is still refused and not billed
     * ({@see TokenRates}).
     *
     * @param array{in_unit: string, out_unit: string, ...} $prices the row's price snapshot
     *
     * @return array{}|array{price_in: string, price_out: string, cache_price_in?: string, in_unit?: string, out_unit?: string}
     */
    public static function ratesOf(array $prices, string $providerId, int $requestPromptTokens): array
    {
        $rates = self::rates($providerId, $requestPromptTokens);
        if ([] === $rates) {
            return [];
        }
        foreach (['in_unit', 'out_unit'] as $side) {
            if (self::countsTokens($prices[$side])) {
                $rates[$side] = self::RATE_UNIT;
            }
        }

        return $rates;
    }

    /**
     * The unit a long-context rate is read in on a side of a row priced in
     * `$unit`: per million tokens where the row counts tokens, else the
     * row's own unit, at which tokens are not billed. Billing and the
     * budget estimate of a chat run read the rates through this, so the
     * estimate is of what the bill will be.
     */
    public static function unitOf(string $unit): string
    {
        return self::countsTokens($unit) ? self::RATE_UNIT : $unit;
    }

    private static function countsTokens(string $unit): bool
    {
        return null !== TokenRates::perToken(1.0, $unit);
    }
}
