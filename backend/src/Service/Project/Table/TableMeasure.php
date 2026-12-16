<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * The one measure of a table question (PJ87), computed over some rows.
 *
 * count counts rows. count_distinct counts the different values of a
 * column. sum, avg, median, min and max read a number column; on a date
 * column min, max and median give a date. A cell that is no number, or
 * a column that writes decimals two ways, refuses the question: a sum
 * that skipped a cell would be a wrong number nobody sees.
 */
final readonly class TableMeasure
{
    public const MEASURES = ['count', 'count_distinct', 'sum', 'avg', 'median', 'min', 'max'];
    public const ON_DATES = ['count', 'count_distinct', 'median', 'min', 'max'];
    private const WORDS = ['count_distinct' => 'Different values', 'sum' => 'Sum', 'avg' => 'Average', 'median' => 'Median', 'min' => 'Smallest', 'max' => 'Largest'];

    /**
     * @param TableDates|null $dates the dates of the column when it is a date column
     */
    public function __construct(
        public string $measure,
        public ?int $column,
        public string $name,
        public ?TableDates $dates = null,
    ) {
    }

    /** "Sum of Amount", or '' for a count of rows. */
    public function title(): string
    {
        return 'count' === $this->measure ? '' : self::WORDS[$this->measure].' of '.$this->name;
    }

    /**
     * The value to order groups by, and the value as the answer writes it.
     *
     * @param list<list<string>> $rows
     *
     * @return array{int|float|string|null, string}
     */
    public function of(array $rows, bool $decimals): array
    {
        if ('count' === $this->measure || null === $this->column) {
            return [\count($rows), (string) \count($rows)];
        }
        if ('count_distinct' === $this->measure) {
            return $this->distinct($rows);
        }
        if (null !== $this->dates) {
            return $this->onDates($rows);
        }

        return $this->onNumbers($rows, $decimals);
    }

    /**
     * Whether a number of the column has decimals, so that every group writes its result the same way.
     *
     * @param list<list<string>> $rows
     */
    public function hasDecimals(array $rows): bool
    {
        if (null === $this->column || null !== $this->dates) {
            return false;
        }
        foreach ($rows as $row) {
            if ('whole' !== (TableNumbers::read(trim($row[$this->column] ?? ''))[1] ?? 'whole')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The currency the cells of a number column write ('' for none), or null when the measure reads no numbers.
     *
     * @param list<list<string>> $rows
     *
     * @throws TableQueryRefused when the cells write different currencies, or some write one and some none
     */
    public function unit(array $rows): ?string
    {
        if (null === $this->column || null !== $this->dates || \in_array($this->measure, ['count', 'count_distinct'], true)) {
            return null;
        }
        $units = [];
        foreach ($rows as $row) {
            $cell = trim($row[$this->column] ?? '');
            if ('' !== $cell) {
                $units[TableNumbers::unit($cell) ?? ''] = true;
            }
        }
        if (\count($units) > 1) {
            throw new TableQueryRefused(sprintf('Column "%s" writes its numbers with different currencies or with and without one (%s), so they cannot be added up. Nothing was computed. Say so.', $this->name, implode(', ', array_map(static fn (string|int $unit): string => '' === $unit ? 'none' : (string) $unit, array_keys($units)))));
        }

        return [] === $units ? '' : (string) array_key_first($units);
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return array{int, string}
     */
    private function distinct(array $rows): array
    {
        $seen = [];
        $empty = 0;
        foreach ($rows as $row) {
            $cell = trim($row[(int) $this->column] ?? '');
            if ('' === $cell) {
                ++$empty;
                continue;
            }
            $date = $this->dates?->key($cell);
            $number = TableNumbers::read($cell)[0] ?? null;
            // Each kind under its own letter, so the text "#500" and the number 5 stay two values.
            $seen[null !== $date ? 'd'.$date : (null !== $number ? 'n'.$number : 't'.TableQuery::folded($cell))] = true;
        }
        $filled = \count($rows) - $empty;

        return [\count($seen), sprintf('%d (over %d %s%s)', \count($seen), $filled, 1 === $filled ? 'value' : 'values', $empty > 0 ? ', '.$empty.' empty' : '')];
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return array{string|null, string}
     */
    private function onDates(array $rows): array
    {
        $keys = [];
        $empty = 0;
        $other = 0;
        foreach ($rows as $row) {
            $cell = trim($row[(int) $this->column] ?? '');
            $key = '' === $cell ? null : $this->dates?->key($cell);
            if (null !== $key) {
                $keys[] = $key;
            } elseif ('' === $cell) {
                ++$empty;
            } else {
                ++$other;
            }
        }
        $counted = sprintf('%d %s%s%s', \count($keys), 1 === \count($keys) ? 'date' : 'dates', $empty > 0 ? ', '.$empty.' empty' : '', $other > 0 ? ', '.$other.' not a date and left out' : '');
        if ([] === $keys) {
            return [null, 'no date ('.$counted.')'];
        }
        sort($keys, \SORT_STRING);
        $value = match ($this->measure) {
            'min' => $keys[0],
            'max' => $keys[\count($keys) - 1],
            default => $keys[intdiv(\count($keys) - 1, 2)],
        };
        $note = 'median' === $this->measure && 0 === \count($keys) % 2 ? ', the earlier of the two middle dates' : '';

        return [$value, $value.' ('.$counted.$note.')'];
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return array{int|float|null, string}
     */
    private function onNumbers(array $rows, bool $decimals): array
    {
        $numbers = [];
        $styles = [];
        $empty = 0;
        foreach ($rows as $row) {
            $cell = trim($row[(int) $this->column] ?? '');
            if ('' === $cell) {
                ++$empty;
                continue;
            }
            $read = TableNumbers::read($cell);
            if (null === $read) {
                throw new TableQueryRefused(sprintf('Column "%s" holds a cell that is no number or can be read two ways ("%s"), so it cannot be computed. Nothing was computed. Say so.', $this->name, TableQuery::shown($cell)));
            }
            $numbers[] = $read[0];
            $styles[$read[1]] = true;
        }
        if (isset($styles['comma'], $styles['dot'])) {
            throw new TableQueryRefused(sprintf('Column "%s" writes decimals with a comma and with a dot, so its numbers can be read two ways. Nothing was computed. Say so.', $this->name));
        }
        $unit = $this->unit($rows);
        $counted = sprintf('%d %s%s', \count($numbers), 1 === \count($numbers) ? 'number' : 'numbers', $empty > 0 ? ', '.$empty.' empty' : '');
        if ([] === $numbers) {
            return [null, 'no number ('.$counted.')'];
        }
        $sum = TableNumbers::sum($numbers);
        if (null === $sum) {
            throw new TableQueryRefused(sprintf('The numbers of column "%s" are too large to add up exactly. Nothing was computed. Say so.', $this->name));
        }
        $value = match ($this->measure) {
            'sum' => $sum,
            'avg' => $sum / \count($numbers),
            'median' => self::median($numbers),
            'min' => min($numbers),
            default => max($numbers),
        };
        $decimals = $decimals || 'avg' === $this->measure || ('median' === $this->measure && 0 !== (int) round($value) % 100);

        return [$value, TableNumbers::written($value, $decimals).('' !== $unit ? ' '.$unit : '').' ('.$counted.')'];
    }

    /** @param non-empty-list<int> $numbers */
    private static function median(array $numbers): float|int
    {
        sort($numbers);
        $middle = intdiv(\count($numbers), 2);

        return 0 === \count($numbers) % 2 ? ($numbers[$middle - 1] + $numbers[$middle]) / 2 : $numbers[$middle];
    }
}
