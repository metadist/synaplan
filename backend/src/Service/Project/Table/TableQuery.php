<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * Computes one question about a table over every row (§0 #211, PJ87): how
 * many rows match some filters, grouped by up to two columns, or the sum,
 * average, smallest or largest of a number column.
 *
 * No code runs and no query language reaches a database: the request is a
 * fixed set of filters, groups and one measure, read from the model's
 * arguments and checked here. Text is compared without case; `<`, `<=`,
 * `>`, `>=` compare numbers (read by {@see TableNumbers}) or dates written
 * as YYYY-MM-DD, and a row whose cell is neither is left out and named.
 * Any other value is compared as text in natural order, so a number inside
 * a name ("Customer 0900") still orders the rows, and the answer says so.
 * A value from the file is shown on one line and cut, so a cell cannot
 * write lines of its own into the answer.
 */
final readonly class TableQuery
{
    public const OPERATORS = ['=', '!=', '<', '<=', '>', '>=', 'contains', 'empty', 'not_empty'];
    public const MEASURES = ['count', 'sum', 'avg', 'min', 'max'];
    public const MAX_FILTERS = 8;
    public const MAX_GROUP_COLUMNS = 2;
    public const MAX_GROUPS = 50;

    public const RULE = 'The server computed this over every row of the whole table. Give these numbers as they are, without a unit or currency the table does not show; do not count or add up rows yourself.';
    public const TOTALS_LEFT_OUT = 'The last line of the table holds the totals of its columns; it is not counted as a row.';

    private const ORDERED = ['<', '<=', '>', '>='];
    private const NO_VALUE = ['empty', 'not_empty'];
    private const ISO_DATE = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?)?$/';
    private const VALUE_CHARS = 60;
    private const EMPTY = '(empty)';
    private const AS_TEXT = ' (compared as text in natural order: "Customer 0901" after "Customer 0900", "Customer 1000" after both)';
    private const MEASURE_WORDS = ['sum' => 'Sum', 'avg' => 'Average', 'min' => 'Smallest', 'max' => 'Largest'];

    /**
     * @param array<string, mixed> $request filters, group_by, measure and column, as the model sent them
     *
     * @throws TableQueryRefused when the request cannot be computed exactly
     */
    public function answer(TableSheet $sheet, array $request): string
    {
        $filters = $this->filters($sheet, $request['filters'] ?? []);
        $groups = $this->groups($sheet, $request['group_by'] ?? []);
        [$measure, $column] = $this->measure($sheet, $request['measure'] ?? 'count', $request['column'] ?? null);

        $rows = $sheet->rows;
        $totals = TableNumbers::endsWithTotals($rows);
        if ($totals) {
            array_pop($rows);
        }
        $leftOut = array_fill(0, \count($filters), 0);
        $matched = [];
        foreach ($rows as $row) {
            if ($this->passes($row, $filters, $leftOut)) {
                $matched[] = $row;
            }
        }

        $lines = [sprintf('Computed by the server over every row of the table (%d rows%s).', \count($rows), '' !== $sheet->name ? ', sheet '.self::shown($sheet->name) : '')];
        if ($totals) {
            $lines[] = self::TOTALS_LEFT_OUT;
        }
        if ([] !== $filters) {
            $lines[] = 'Filters: '.implode(' · ', array_map(static fn (array $filter): string => $filter['label'], $filters));
        }
        foreach ($filters as $at => $filter) {
            if ($leftOut[$at] > 0) {
                $lines[] = sprintf('Left out of %s: %d %s whose cell is no %s.', $filter['label'], $leftOut[$at], 1 === $leftOut[$at] ? 'row' : 'rows', 'date' === $filter['kind'] ? 'date written as YYYY-MM-DD' : 'number');
            }
        }
        $lines[] = 'Rows that match: '.\count($matched);
        array_push($lines, ...$this->result($sheet, $matched, $groups, $measure, $column));
        $lines[] = self::RULE;

        return implode("\n", $lines);
    }

    /**
     * @return list<array{index: int, op: string, value: string, kind: string, number: int|null, label: string}>
     */
    private function filters(TableSheet $sheet, mixed $raw): array
    {
        if (!\is_array($raw)) {
            throw new TableQueryRefused('Pass "filters" as a list of {column, op, value}. Nothing was computed.');
        }
        if (\count($raw) > self::MAX_FILTERS) {
            throw new TableQueryRefused(sprintf('Use at most %d filters. Nothing was computed.', self::MAX_FILTERS));
        }
        $out = [];
        foreach ($raw as $filter) {
            if (!\is_array($filter)) {
                throw new TableQueryRefused('Each filter is {column, op, value}. Nothing was computed.');
            }
            $index = $this->column($sheet, $filter['column'] ?? null);
            $op = \is_string($filter['op'] ?? null) ? trim($filter['op']) : '';
            if (!\in_array($op, self::OPERATORS, true)) {
                throw new TableQueryRefused(sprintf('Unknown operator "%s". Use one of: %s. Nothing was computed.', self::shown($op), implode(' ', self::OPERATORS)));
            }
            $value = self::scalar($filter['value'] ?? null);
            if (null === $value && !\in_array($op, self::NO_VALUE, true)) {
                throw new TableQueryRefused(sprintf('The filter on "%s" needs a value. Nothing was computed.', $sheet->columns[$index]));
            }
            $value ??= '';
            $kind = 'text';
            $number = null;
            if (\in_array($op, self::ORDERED, true)) {
                $number = TableNumbers::read($value)[0] ?? null;
                $kind = null !== $number ? 'number' : (1 === preg_match(self::ISO_DATE, trim($value)) ? 'date' : 'text');
            }
            $label = $sheet->columns[$index].' '.$op.(\in_array($op, self::NO_VALUE, true) ? '' : ' '.self::shown($value)).('text' === $kind && \in_array($op, self::ORDERED, true) ? self::AS_TEXT : '');
            $out[] = ['index' => $index, 'op' => $op, 'value' => trim($value), 'kind' => $kind, 'number' => $number, 'label' => $label];
        }

        return $out;
    }

    /** @return list<int> */
    private function groups(TableSheet $sheet, mixed $raw): array
    {
        if (\is_string($raw)) {
            $raw = [$raw];
        }
        if (!\is_array($raw)) {
            throw new TableQueryRefused('Pass "group_by" as a list of column names. Nothing was computed.');
        }
        if (\count($raw) > self::MAX_GROUP_COLUMNS) {
            throw new TableQueryRefused(sprintf('Group by at most %d columns. Nothing was computed.', self::MAX_GROUP_COLUMNS));
        }

        return array_values(array_map(fn (mixed $name): int => $this->column($sheet, $name), $raw));
    }

    /** @return array{string, int|null} */
    private function measure(TableSheet $sheet, mixed $raw, mixed $column): array
    {
        $measure = \is_string($raw) ? strtolower(trim($raw)) : '';
        if (!\in_array($measure, self::MEASURES, true)) {
            throw new TableQueryRefused(sprintf('Unknown measure "%s". Use one of: %s. Nothing was computed.', self::shown(\is_string($raw) ? $raw : ''), implode(' ', self::MEASURES)));
        }
        if ('count' === $measure) {
            return [$measure, null];
        }
        if (null === self::scalar($column)) {
            throw new TableQueryRefused(sprintf('%s needs the name of a number column in "column". Nothing was computed.', $measure));
        }

        return [$measure, $this->column($sheet, $column)];
    }

    private function column(TableSheet $sheet, mixed $name): int
    {
        $wanted = self::folded(self::scalar($name) ?? '');
        foreach ($sheet->columns as $index => $column) {
            if ('' !== $wanted && self::folded($column) === $wanted) {
                return $index;
            }
        }

        throw new TableQueryRefused(sprintf('There is no column "%s". The columns are: %s. Nothing was computed.', self::shown(self::scalar($name) ?? ''), implode(', ', array_map(self::shown(...), $sheet->columns))));
    }

    /**
     * @param list<string>                                                                                        $row
     * @param list<array{index: int, op: string, value: string, kind: string, number: int|null, label: string}> $filters
     * @param array<int, int>                                                                                     $leftOut rows left out per filter, because their cell could not be compared
     */
    private function passes(array $row, array $filters, array &$leftOut): bool
    {
        foreach ($filters as $at => $filter) {
            $cell = trim($row[$filter['index']] ?? '');
            $passes = match ($filter['op']) {
                'empty' => '' === $cell,
                'not_empty' => '' !== $cell,
                'contains' => '' !== $filter['value'] && false !== mb_stripos($cell, $filter['value']),
                '=' => self::equal($cell, $filter['value']),
                '!=' => !self::equal($cell, $filter['value']),
                default => self::ordered($cell, $filter),
            };
            if (null === $passes) {
                if ('' !== $cell) {
                    ++$leftOut[$at];
                }

                return false;
            }
            if (!$passes) {
                return false;
            }
        }

        return true;
    }

    private static function equal(string $cell, string $value): bool
    {
        if (self::folded($cell) === self::folded($value)) {
            return true;
        }
        $left = TableNumbers::read($cell);
        $right = TableNumbers::read($value);

        return null !== $left && null !== $right && $left[0] === $right[0];
    }

    /**
     * @param array{index: int, op: string, value: string, kind: string, number: int|null, label: string} $filter
     *
     * @return bool|null null when the cell holds no number or no date to compare
     */
    private static function ordered(string $cell, array $filter): ?bool
    {
        if ('number' === $filter['kind']) {
            $read = TableNumbers::read($cell);
            if (null === $read) {
                return null;
            }
            $order = $read[0] <=> $filter['number'];
        } elseif ('date' === $filter['kind']) {
            if (1 !== preg_match(self::ISO_DATE, $cell)) {
                return null;
            }
            $order = strcmp(substr($cell, 0, \strlen($filter['value'])), $filter['value']) <=> 0;
        } else {
            if ('' === $cell) {
                return false;
            }
            $order = strnatcasecmp($cell, $filter['value']) <=> 0;
        }

        return match ($filter['op']) {
            '<' => $order < 0,
            '<=' => $order <= 0,
            '>' => $order > 0,
            default => $order >= 0,
        };
    }

    /**
     * @param list<list<string>> $matched
     * @param list<int>          $groups
     *
     * @return list<string>
     */
    private function result(TableSheet $sheet, array $matched, array $groups, string $measure, ?int $column): array
    {
        $decimals = null !== $column && self::hasDecimals($matched, $column);
        if ([] === $groups) {
            return null === $column ? [] : [self::MEASURE_WORDS[$measure].' of '.$sheet->columns[$column].': '.$this->computed($sheet, $matched, $measure, $column, $decimals)];
        }
        $byGroup = [];
        foreach ($matched as $row) {
            $key = implode(' · ', array_map(static fn (int $index): string => self::shown($row[$index] ?? ''), $groups));
            $byGroup[$key][] = $row;
        }
        uksort($byGroup, static fn (int|string $a, int|string $b): int => [\count($byGroup[$b]), (string) $a] <=> [\count($byGroup[$a]), (string) $b]);

        $names = implode(' and ', array_map(static fn (int $index): string => $sheet->columns[$index], $groups));
        $lines = [null === $column ? 'Rows that match, by '.$names.':' : self::MEASURE_WORDS[$measure].' of '.$sheet->columns[$column].', by '.$names.':'];
        foreach (\array_slice($byGroup, 0, self::MAX_GROUPS, true) as $key => $rows) {
            $lines[] = '- '.$key.': '.(null === $column ? (string) \count($rows) : $this->computed($sheet, $rows, $measure, $column, $decimals));
        }
        if (\count($byGroup) > self::MAX_GROUPS) {
            $lines[] = sprintf('The first %d of %d groups are shown.', self::MAX_GROUPS, \count($byGroup));
        }

        return $lines;
    }

    /** @param list<list<string>> $rows */
    private function computed(TableSheet $sheet, array $rows, string $measure, int $column, bool $decimals): string
    {
        $numbers = [];
        $styles = [];
        $empty = 0;
        foreach ($rows as $row) {
            $cell = trim($row[$column] ?? '');
            if ('' === $cell) {
                ++$empty;
                continue;
            }
            $read = TableNumbers::read($cell);
            if (null === $read) {
                throw new TableQueryRefused(sprintf('Column "%s" holds a cell that is no number or can be read two ways ("%s"), so it cannot be computed. Nothing was computed. Say so.', $sheet->columns[$column], self::shown($cell)));
            }
            $numbers[] = $read[0];
            $styles[$read[1]] = true;
        }
        if (isset($styles['comma'], $styles['dot'])) {
            throw new TableQueryRefused(sprintf('Column "%s" writes decimals with a comma and with a dot, so its numbers can be read two ways. Nothing was computed. Say so.', $sheet->columns[$column]));
        }
        $counted = sprintf('%d %s%s', \count($numbers), 1 === \count($numbers) ? 'number' : 'numbers', $empty > 0 ? ', '.$empty.' empty' : '');
        if ([] === $numbers) {
            return 'no number ('.$counted.')';
        }
        $decimals = $decimals || 'avg' === $measure;
        $value = match ($measure) {
            'sum' => array_sum($numbers),
            'avg' => array_sum($numbers) / \count($numbers),
            'min' => min($numbers),
            default => max($numbers),
        };

        return TableNumbers::written($value, $decimals).' ('.$counted.')';
    }

    /**
     * Whether a number of the column has decimals, so that every group writes its result the same way.
     *
     * @param list<list<string>> $rows
     */
    private static function hasDecimals(array $rows, int $column): bool
    {
        foreach ($rows as $row) {
            $style = TableNumbers::read(trim($row[$column] ?? ''))[1] ?? 'whole';
            if ('whole' !== $style) {
                return true;
            }
        }

        return false;
    }

    private static function scalar(mixed $value): ?string
    {
        if (\is_int($value) || \is_float($value)) {
            return (string) $value;
        }

        return \is_string($value) && '' !== trim($value) ? $value : null;
    }

    private static function folded(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }

    /** A value on one line, cut to a short length. */
    private static function shown(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        $value = '' === $value ? self::EMPTY : $value;

        return mb_strlen($value) > self::VALUE_CHARS ? mb_substr($value, 0, self::VALUE_CHARS).'…' : $value;
    }
}
