<?php

declare(strict_types=1);

namespace App\Model;

use App\DTO\CostResult;

/**
 * A fee the installation pays on top of a provider's price, added to the
 * cost of a call: the card fee on prepaid credit, for example.
 *
 * The cost of a usage row is what the call cost the installation, so the
 * fee is part of it and the markup comes on top of both. The price snapshot
 * names the percent ({@see SNAPSHOT_KEY}), so a row tells what it was
 * billed with, and {@see ProviderReportedCost} adds the same fee to an
 * amount the provider reports in place of the catalog price.
 */
final class FeeOnProviderCost
{
    public const SNAPSHOT_KEY = 'provider_fee_percent';

    /** The cost with the fee added; the same cost when there is none. */
    public static function add(CostResult $cost, float $percent): CostResult
    {
        if ($percent <= 0.0) {
            return $cost;
        }

        $factor = 1.0 + $percent / 100.0;
        $total = round((float) $cost->totalCost * $factor, 6);
        $input = round((float) $cost->inputCost * $factor, 6);
        $money = static fn (float $amount): string => number_format($amount, 6, '.', '');

        // Output is what is left of the total, so input and output still add up after rounding.
        return new CostResult(
            totalCost: $money($total),
            inputCost: $money($input),
            outputCost: $money($total - $input),
            cacheSavings: $money((float) $cost->cacheSavings * $factor),
            priceSnapshot: [...$cost->priceSnapshot, self::SNAPSHOT_KEY => $percent],
            billedInputTokens: $cost->billedInputTokens,
        );
    }

    /** The percent a cost was given, or 0 when it has none. */
    public static function percentOf(CostResult $cost): float
    {
        $percent = $cost->priceSnapshot[self::SNAPSHOT_KEY] ?? null;

        return is_int($percent) || is_float($percent) ? max(0.0, (float) $percent) : 0.0;
    }
}
