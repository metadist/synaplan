<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * How the server reads a number in a table cell, shared by the counts
 * ({@see TableCounter}) and the computed answers ({@see TableQuery}).
 *
 * A number is kept in hundredths, so that a sum of money adds up exactly. A
 * cell that can be read two ways is no number: `1.234` is a thousand in
 * German and a little over one in English. Neither is a number of more
 * than 16 digits: it is an ID, and its hundredths would not fit.
 */
final class TableNumbers
{
    /** What the first cell of a line of totals says, in the languages of the app. */
    private const TOTAL_WORDS = ['total', 'totals', 'sum', 'grand total', 'summe', 'gesamt', 'gesamtsumme', 'insgesamt', 'suma', 'somme', 'toplam', '∑', 'σ'];

    private const MONEY = '/^(?:€|\$|£)\s*|\s*(?:€|\$|£|EUR|USD|CHF|GBP)$/u';
    /** The longest whole part whose hundredths still fit an integer. */
    private const MAX_DIGITS = 16;

    /** The currency a cell writes with its number (€, $, £, EUR, USD, CHF, GBP), or null. */
    public static function unit(string $cell): ?string
    {
        if (1 !== preg_match('/^(€|\$|£)\s*\S|\S\s*(€|\$|£|EUR|USD|CHF|GBP)$/u', trim($cell), $m)) {
            return null;
        }
        $unit = '' !== $m[1] ? $m[1] : $m[2];

        return ['EUR' => '€', 'USD' => '$', 'GBP' => '£'][$unit] ?? $unit;
    }

    /**
     * A cell as hundredths and the way its decimals are written, or null when
     * it is no number or can be read two ways.
     *
     * @return array{0: int, 1: 'whole'|'comma'|'dot'}|null
     */
    public static function read(string $cell): ?array
    {
        $cell = trim((string) preg_replace(self::MONEY, '', trim($cell)));
        if (\strlen($cell) > 18) {
            return null;
        }
        if (1 === preg_match('/^(-?)(\d{1,'.self::MAX_DIGITS.'})$/', $cell, $m)) {
            return [self::hundredths($m[1], $m[2], ''), 'whole'];
        }
        if (1 === preg_match('/^(-?)(\d{1,'.self::MAX_DIGITS.'})([.,])(\d{1,2})$/', $cell, $m)) {
            return [self::hundredths($m[1], $m[2], $m[4]), ',' === $m[3] ? 'comma' : 'dot'];
        }
        foreach (['comma' => ['\.', ','], 'dot' => [',', '\.']] as $style => [$thousand, $decimal]) {
            if (1 !== preg_match('/^(-?)(\d{1,3}(?:'.$thousand.'\d{3})+)(?:'.$decimal.'(\d{1,2}))?$/', $cell, $m)) {
                continue;
            }
            $whole = (string) preg_replace('/\D/', '', $m[2]);
            if (\strlen($whole) > self::MAX_DIGITS) {
                return null;
            }
            // One group of three and no decimals: a thousand or a decimal, nobody can tell.
            if (!isset($m[3]) && \strlen($whole) <= 6 && 1 === preg_match_all('/\D/', $m[2])) {
                return null;
            }

            return [self::hundredths($m[1], $whole, $m[3] ?? ''), $style];
        }

        return null;
    }

    /**
     * The sum of some numbers in hundredths, or null when it is too large to hold exactly.
     *
     * @param list<int> $numbers
     */
    public static function sum(array $numbers): ?int
    {
        $sum = 0;
        foreach ($numbers as $number) {
            if ($number > 0 ? $sum > \PHP_INT_MAX - $number : $sum < \PHP_INT_MIN - $number) {
                return null;
            }
            $sum += $number;
        }

        return $sum;
    }

    /** Hundredths written out, with two decimals when the column has decimals. */
    public static function written(int|float $hundredths, bool $decimals): string
    {
        $hundredths = (int) round($hundredths);
        $sign = $hundredths < 0 ? '-' : '';
        $whole = intdiv(abs($hundredths), 100);

        return $decimals ? sprintf('%s%d.%02d', $sign, $whole, abs($hundredths) % 100) : $sign.$whole;
    }

    /**
     * Whether the last row is a typed line of totals: each of its cells is
     * empty, a word for "total", or the sum of the numbers above it, and at
     * least one cell is such a sum. A row with a name of its own stays a row.
     *
     * @param list<list<string>> $rows
     */
    public static function endsWithTotals(array $rows): bool
    {
        if (\count($rows) < 3) {
            return false;
        }
        $last = array_pop($rows);
        $sums = 0;
        foreach ($last as $index => $cell) {
            if ('' === $cell || \in_array(mb_strtolower(trim($cell, " \t:")), self::TOTAL_WORDS, true)) {
                continue;
            }
            $total = self::read($cell);
            $above = 0;
            foreach (array_column($rows, $index) as $value) {
                $read = '' === $value ? [0] : self::read($value);
                if (null === $read) {
                    return false;
                }
                $above += $read[0];
            }
            if (null === $total || 0 === $above || $total[0] !== $above) {
                return false;
            }
            ++$sums;
        }

        return $sums > 0;
    }

    private static function hundredths(string $sign, string $whole, string $decimals): int
    {
        $value = (int) $whole * 100 + (int) str_pad($decimals, 2, '0');

        return '-' === $sign ? -$value : $value;
    }
}
