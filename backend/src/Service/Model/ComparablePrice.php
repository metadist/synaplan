<?php

declare(strict_types=1);

namespace App\Service\Model;

use App\Entity\Model;
use App\Service\Usage\CostCalculationService;

/**
 * One price per model that the model lists can compare.
 *
 * Catalog prices are written in the unit of the provider, so the prices of one
 * list can be per hour and per minute. {@see CostCalculationService::normaliseToPerUnit()}
 * brings them to one second, one token or one character. This class names that
 * unit and scales the amount to a readable size. Prices of different units,
 * such as characters and tokens, are not comparable.
 */
final class ComparablePrice
{
    /**
     * Input and output add up when they share the unit. Otherwise the output
     * is the price: it is what the person asked for.
     *
     * @return array{amount: float, unit: string}|null null when the model costs nothing or its price is not known
     */
    public static function of(Model $model): ?array
    {
        $in = CostCalculationService::normaliseToPerUnit($model->getPriceIn(), $model->getInUnit());
        $out = CostCalculationService::normaliseToPerUnit($model->getPriceOut(), $model->getOutUnit());
        if ($in <= 0.0 && $out <= 0.0) {
            return null;
        }

        [$inUnit] = self::unit($model->getInUnit());
        [$outUnit] = self::unit($model->getOutUnit());
        [$perUnit, $catalogUnit] = match (true) {
            $out <= 0.0 => [$in, $model->getInUnit()],
            $inUnit === $outUnit => [$in + $out, $model->getOutUnit()],
            default => [$out, $model->getOutUnit()],
        };
        [$unit, $scale] = self::unit($catalogUnit);

        // The conversion there and back leaves float noise, which would move a
        // price that lies exactly on a limit of the cost label.
        return ['amount' => round($perUnit * $scale, 10), 'unit' => $unit];
    }

    /**
     * @return array{string, int} the shared unit, and how many billable units it holds
     */
    private static function unit(string $catalogUnit): array
    {
        $catalogUnit = strtolower($catalogUnit);

        return match ($catalogUnit) {
            'per1m', 'per1mtokens', 'per1k', 'per1000', 'per1' => ['1M tokens', 1_000_000],
            'perchar', 'per1mchars', 'per1000chars' => ['1M characters', 1_000_000],
            'persec', 'persecond', 'permin', 'perhour' => ['hour', 3_600],
            'perpic', 'perimage' => ['image', 1],
            'per_generation', 'pergeneration', 'perrequest', 'per_request' => ['generation', 1],
            default => [$catalogUnit, 1],
        };
    }
}
