<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * Counts a table, so that nobody has to count it by reading.
 *
 * It gives the number of rows, how often each value stands in a column with
 * few different values, how often two such values stand in one row, and the
 * sum of a column of numbers. A number is only added up when it can be read
 * one way: `1.234` is a thousand in German and a little over one in English,
 * so a column with such a cell gets no sum.
 */
final class TableCounter
{
    /** The longest text one table's numbers may take. */
    public const MAX_CHARS = 3_000;

    public const TOTALS_LEFT_OUT = '- The last line of the table holds the totals of its columns. It is not counted as a row and not added to a sum.';

    /** What the first cell of a line of totals says, in the languages of the app. */
    private const TOTAL_WORDS = ['total', 'totals', 'sum', 'grand total', 'summe', 'gesamt', 'gesamtsumme', 'insgesamt', 'suma', 'somme', 'toplam', '∑', 'σ'];

    /** A column with more different values than this is not listed value by value. */
    private const FEW = 12;
    private const MAX_FEW_COLUMNS = 5;
    private const MAX_PAIR_CELLS = 48;
    private const VALUE_CHARS = 40;
    private const HEAD_CHARS = 600;
    private const EMPTY = '(empty)';
    private const MONEY = '/^(?:€|\$|£)\s*|\s*(?:€|\$|£|EUR|USD|CHF|GBP)$/u';

    /**
     * @return list<string> the lines for the chat, the most useful first
     */
    public function lines(TableSheet $sheet): array
    {
        $totals = self::endsWithTotals($sheet->rows);
        if ($totals) {
            $sheet = new TableSheet($sheet->name, $sheet->columns, \array_slice($sheet->rows, 0, -1));
        }
        $rows = \count($sheet->rows);
        $head = sprintf('%d rows. Columns: %s', $rows, implode(', ', $sheet->columns));
        $lines = [mb_strlen($head) > self::HEAD_CHARS ? mb_substr($head, 0, self::HEAD_CHARS).'…' : $head];
        if ($totals) {
            $lines[] = self::TOTALS_LEFT_OUT;
        }

        $few = [];
        $sums = [];
        foreach ($sheet->columns as $index => $column) {
            $cells = array_column($sheet->rows, $index);
            $counts = array_count_values(array_map(static fn (string $cell): string => '' === $cell ? self::EMPTY : $cell, $cells));
            if (\count($counts) <= self::FEW && \count($counts) < $rows) {
                $few[$index] = $counts;
                $lines[] = '- '.$column.': '.self::listed($counts);
            }
            $sum = self::sum($cells);
            if (null !== $sum) {
                $sums[] = '- '.$column.': '.$sum;
            }
        }
        array_push($lines, ...$sums, ...$this->pairs($sheet, \array_slice($few, 0, self::MAX_FEW_COLUMNS, true)));

        return self::fitted($lines);
    }

    /**
     * Whether the last row is a typed line of totals: each of its cells is
     * empty, a word for "total", or the sum of the numbers above it, and at
     * least one cell is such a sum. A row with a name of its own stays a row.
     *
     * @param list<list<string>> $rows
     */
    private static function endsWithTotals(array $rows): bool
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
            $total = self::number($cell);
            $above = 0;
            foreach (array_column($rows, $index) as $value) {
                $read = '' === $value ? [0] : self::number($value);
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

    /**
     * How often two values of two columns with few values stand in one row.
     *
     * @param array<int, array<string, int>> $few the value counts per column index
     *
     * @return list<string>
     */
    private function pairs(TableSheet $sheet, array $few): array
    {
        $lines = [];
        $indexes = array_keys($few);
        foreach ($indexes as $at => $left) {
            foreach (\array_slice($indexes, $at + 1) as $right) {
                if (\count($few[$left]) * \count($few[$right]) > self::MAX_PAIR_CELLS) {
                    continue;
                }
                $counts = [];
                foreach ($sheet->rows as $row) {
                    $pair = self::shown($row[$left]).' + '.self::shown($row[$right]);
                    $counts[$pair] = ($counts[$pair] ?? 0) + 1;
                }
                $lines[] = '- '.$sheet->columns[$left].' and '.$sheet->columns[$right].': '.self::listed($counts, false);
            }
        }

        return $lines;
    }

    /**
     * The values with their counts, the most frequent first, equal counts by name.
     *
     * @param array<int|string, int> $counts
     */
    private static function listed(array $counts, bool $shorten = true): string
    {
        uksort($counts, static fn (int|string $a, int|string $b): int => [$counts[$b], (string) $a] <=> [$counts[$a], (string) $b]);
        $parts = [];
        foreach ($counts as $value => $count) {
            $parts[] = ($shorten ? self::shown((string) $value) : (string) $value).' '.$count;
        }

        return implode(' · ', $parts);
    }

    private static function shown(string $value): string
    {
        $value = '' === $value ? self::EMPTY : $value;

        return mb_strlen($value) > self::VALUE_CHARS ? mb_substr($value, 0, self::VALUE_CHARS).'…' : $value;
    }

    /**
     * The sum, the smallest and the largest of a column whose filled cells are all numbers, or null.
     *
     * @param list<string> $cells
     */
    private static function sum(array $cells): ?string
    {
        $numbers = [];
        $styles = [];
        $empty = 0;
        foreach ($cells as $cell) {
            if ('' === $cell) {
                ++$empty;
                continue;
            }
            $read = self::number($cell);
            if (null === $read) {
                return null;
            }
            $numbers[] = $read[0];
            $styles[$read[1]] = true;
        }
        if ([] === $numbers || isset($styles['comma'], $styles['dot'])) {
            return null;
        }
        $decimals = isset($styles['comma']) || isset($styles['dot']);

        return sprintf(
            'sum %s · smallest %s · largest %s · %d numbers%s',
            self::written(array_sum($numbers), $decimals),
            self::written(min($numbers), $decimals),
            self::written(max($numbers), $decimals),
            \count($numbers),
            $empty > 0 ? ', '.$empty.' empty' : '',
        );
    }

    /**
     * A cell as hundredths and the way its decimals are written, or null when
     * it is no number or can be read two ways.
     *
     * @return array{0: int, 1: 'whole'|'comma'|'dot'}|null
     */
    private static function number(string $cell): ?array
    {
        $cell = trim((string) preg_replace(self::MONEY, '', trim($cell)));
        if (\strlen($cell) > 18) {
            return null;
        }
        if (1 === preg_match('/^(-?)(\d+)$/', $cell, $m)) {
            return [self::hundredths($m[1], $m[2], ''), 'whole'];
        }
        if (1 === preg_match('/^(-?)(\d+)([.,])(\d{1,2})$/', $cell, $m)) {
            return [self::hundredths($m[1], $m[2], $m[4]), ',' === $m[3] ? 'comma' : 'dot'];
        }
        foreach (['comma' => ['\.', ','], 'dot' => [',', '\.']] as $style => [$thousand, $decimal]) {
            if (1 !== preg_match('/^(-?)(\d{1,3}(?:'.$thousand.'\d{3})+)(?:'.$decimal.'(\d{1,2}))?$/', $cell, $m)) {
                continue;
            }
            $whole = (string) preg_replace('/\D/', '', $m[2]);
            // One group of three and no decimals: a thousand or a decimal, nobody can tell.
            if (!isset($m[3]) && \strlen($whole) <= 6 && 1 === preg_match_all('/\D/', $m[2])) {
                return null;
            }

            return [self::hundredths($m[1], $whole, $m[3] ?? ''), $style];
        }

        return null;
    }

    private static function hundredths(string $sign, string $whole, string $decimals): int
    {
        $value = (int) $whole * 100 + (int) str_pad($decimals, 2, '0');

        return '-' === $sign ? -$value : $value;
    }

    private static function written(int|float $hundredths, bool $decimals): string
    {
        $hundredths = (int) $hundredths;
        $sign = $hundredths < 0 ? '-' : '';
        $whole = intdiv(abs($hundredths), 100);

        return $decimals ? sprintf('%s%d.%02d', $sign, $whole, abs($hundredths) % 100) : $sign.$whole;
    }

    /**
     * The lines that fit the room, in order; a line that does not fit is left out.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function fitted(array $lines): array
    {
        $out = [];
        $used = 0;
        foreach ($lines as $line) {
            $length = mb_strlen($line) + 1;
            if ($used + $length > self::MAX_CHARS) {
                continue;
            }
            $out[] = $line;
            $used += $length;
        }

        return $out;
    }
}
