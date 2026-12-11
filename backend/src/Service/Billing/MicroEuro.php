<?php

declare(strict_types=1);

namespace App\Service\Billing;

/**
 * Money as whole millionths of a euro, the precision BUSELOG stores a cost in.
 *
 * {@see CreditLedger} adds and subtracts credit in this unit, so the sums of
 * the ledger are integer arithmetic and never drift by a float's last digit.
 * Two figures reach the ledger as a float: the cost of a month times the
 * markup, and the top-ups of a month. Each is rounded once on the way in, to
 * the nearest millionth, half away from zero. The budget check itself
 * ({@see CostBudgetCalculator}) still compares floats, as it did before
 * there was credit.
 */
final class MicroEuro
{
    public const PER_EURO = 1_000_000;

    private const DECIMALS = 6;

    /**
     * A decimal string from the database ("10.00", "-0.250000") in
     * millionths of a euro. Digits past the sixth decimal are rounded.
     */
    public static function fromDecimal(string $euros): int
    {
        $euros = trim($euros);
        if (1 !== preg_match('/^(-?)(\d+)(?:\.(\d{1,6}))?$/', $euros, $parts)) {
            // Not plain decimal text of at most six places: the float rule applies.
            return self::fromFloat((float) $euros);
        }

        $micro = (int) $parts[2] * self::PER_EURO + (int) str_pad($parts[3] ?? '', self::DECIMALS, '0');

        return '-' === $parts[1] ? -$micro : $micro;
    }

    /** A float amount of euros, rounded to the nearest millionth. */
    public static function fromFloat(float $euros): int
    {
        return (int) round($euros * self::PER_EURO);
    }

    /** The amount as a decimal string with six places, as a DECIMAL column takes it. */
    public static function toDecimal(int $micro): string
    {
        $absolute = abs($micro);

        return sprintf('%s%d.%06d', $micro < 0 ? '-' : '', intdiv($absolute, self::PER_EURO), $absolute % self::PER_EURO);
    }

    /** The amount in euros as a float, for the figures the budget response rounds to cents. */
    public static function toFloat(int $micro): float
    {
        return $micro / self::PER_EURO;
    }
}
