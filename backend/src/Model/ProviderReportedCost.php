<?php

declare(strict_types=1);

namespace App\Model;

use App\DTO\CostResult;

/**
 * Bills a call at what the provider says it charged.
 *
 * A provider whose price differs per request (OpenRouter picks the host)
 * reports the charged amount in US dollars as `provider_cost` in the call's
 * usage. That amount is the raw cost of the usage row. The catalog price
 * stays the estimate before the call and the fallback after it: when the
 * provider named no amount, or zero for a call that spent tokens, the row is
 * billed at the catalog price, so a call is never stored as free by mistake.
 *
 * The price snapshot records which of the two was billed (`cost_source`) and,
 * for a reported amount, what the catalog price would have been
 * (`catalog_cost`).
 *
 * A fee the installation pays on the provider's price ({@see FeeOnProviderCost})
 * is in the estimate already. The reported amount gets the same fee, and the
 * snapshot keeps the amount as reported (`reported_cost`) beside the cost.
 */
final class ProviderReportedCost
{
    public const USAGE_KEY = 'provider_cost';
    public const SOURCE_PROVIDER = 'provider';
    public const SOURCE_CATALOG = 'catalog';

    /**
     * @param array<array-key, mixed> $usage the usage the provider call returned
     */
    public static function settle(CostResult $estimate, array $usage): CostResult
    {
        if (!\array_key_exists(self::USAGE_KEY, $usage)) {
            return $estimate;
        }

        $reported = $usage[self::USAGE_KEY];
        $isUsable = (\is_int($reported) || \is_float($reported))
            && ($reported > 0 || (0 == $reported && !self::spentTokens($estimate, $usage)));
        if (!$isUsable) {
            return new CostResult(
                totalCost: $estimate->totalCost,
                inputCost: $estimate->inputCost,
                outputCost: $estimate->outputCost,
                cacheSavings: $estimate->cacheSavings,
                priceSnapshot: [...$estimate->priceSnapshot, 'cost_source' => self::SOURCE_CATALOG],
                billedInputTokens: $estimate->billedInputTokens,
            );
        }

        $estimated = (float) $estimate->totalCost;
        // The provider names one amount. Input and output keep the shares the
        // catalog price gives them, so the per-direction figures still add up.
        $inputShare = $estimated > 0 ? (float) $estimate->inputCost / $estimated : 0.0;
        // The fee the estimate carries is paid on the reported amount as well.
        $feePercent = FeeOnProviderCost::percentOf($estimate);
        $cost = $reported * (1.0 + $feePercent / 100.0);
        $inputCost = $cost * $inputShare;

        return new CostResult(
            totalCost: number_format($cost, 6, '.', ''),
            inputCost: number_format($inputCost, 6, '.', ''),
            outputCost: number_format($cost - $inputCost, 6, '.', ''),
            cacheSavings: '0.000000',
            priceSnapshot: [
                ...$estimate->priceSnapshot,
                'price_known' => true,
                'cost_source' => self::SOURCE_PROVIDER,
                'catalog_cost' => $estimate->totalCost,
                ...($feePercent > 0.0 ? ['reported_cost' => number_format((float) $reported, 6, '.', '')] : []),
            ],
            billedInputTokens: $estimate->billedInputTokens,
        );
    }

    /**
     * Whether the call used tokens, by any count at hand. A usage may name
     * the directions without a total, or no count at all: the usage row then
     * estimates the tokens from the text, and the estimate carries them.
     *
     * @param array<array-key, mixed> $usage
     */
    private static function spentTokens(CostResult $estimate, array $usage): bool
    {
        foreach (['total_tokens', 'prompt_tokens', 'completion_tokens'] as $count) {
            if (is_numeric($usage[$count] ?? null) && $usage[$count] > 0) {
                return true;
            }
        }

        return $estimate->billedInputTokens > 0 || (float) $estimate->totalCost > 0;
    }
}
