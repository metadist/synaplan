<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * Computes one question about a table over every row (§0 #211, PJ87): how
 * many rows match some filters, grouped by up to two columns (a date
 * column by day, week, month, quarter, year or weekday), or a count of
 * different values, a sum, average, median, smallest or largest value.
 * Groups can be ordered by their result and cut to the top ones, so "the
 * day with the most orders" is one question.
 *
 * No code runs and no query language reaches a database: the request is a
 * fixed set of filters, groups and one measure, read from the model's
 * arguments and checked here. Text is compared without case. Dates are
 * read however they are written ({@see TableDates}); a date like
 * 01/06/2026 whose order of day and month nothing shows is refused, never
 * guessed. `<`, `<=`, `>`, `>=` compare numbers, dates, or a text column
 * in an order every cell has ({@see TableTextOrder}). A row whose cell
 * cannot be compared is left out and named.
 * A value or a column name from the file is shown on one line and cut, so
 * a cell cannot write lines of its own into the answer. Rows are one group
 * when their values are the same text without case, as a filter compares
 * them, however long the values are.
 *
 * @phpstan-type Group array{label: string, value: int|float|string|null, text: string, rows: int}
 */
final readonly class TableQuery
{
    public const OPERATORS = ['=', '!=', '<', '<=', '>', '>=', 'contains', 'empty', 'not_empty'];
    public const MEASURES = TableMeasure::MEASURES;
    public const ORDERS = ['desc', 'asc'];
    public const MAX_FILTERS = 8;
    public const MAX_GROUP_COLUMNS = 2;
    public const MAX_GROUPS = 50;

    public const RULE = 'The server computed this over every row of the whole table. Give these numbers as they are and do not count or add up rows yourself. Write a currency or unit only where a result above names one.';
    public const TOTALS_LEFT_OUT = 'The last line of the table holds the totals of its columns; it is not counted as a row.';

    private const ORDERED = ['<', '<=', '>', '>='];
    private const NO_VALUE = ['empty', 'not_empty'];
    /** A year or a month of one, as a date filter on a date column takes it: 2026, 2026-06. */
    private const DATE_PREFIX = '/^\d{4}(?:-\d{2})?$/';
    private const VALUE_CHARS = 60;
    private const EMPTY = '(empty)';
    private const NO_DATE = '(no date)';
    /** Between the values of two group columns in a group's key: a character no cell is compared by. */
    private const BETWEEN_VALUES = "\x1F";

    /**
     * @param array<string, mixed> $request filters, group_by, date_part, measure, column, order, limit and date_order, as the model sent them
     *
     * @throws TableQueryRefused when the request cannot be computed exactly
     */
    public function answer(TableSheet $sheet, array $request): string
    {
        $rows = $sheet->rows;
        $totals = TableNumbers::endsWithTotals($rows);
        if ($totals) {
            array_pop($rows);
        }
        $asked = $this->dateOrder($request['date_order'] ?? null);
        $notes = [];
        $filters = $this->filters($sheet, $rows, $request['filters'] ?? [], $asked, $notes);
        [$groups, $part] = $this->groups($sheet, $rows, $request['group_by'] ?? [], $request['date_part'] ?? null, $asked, $notes);
        $measure = $this->measure($sheet, $rows, $request['measure'] ?? 'count', $request['column'] ?? null, $asked, $notes);
        [$order, $limit] = $this->cut($request['order'] ?? null, $request['limit'] ?? null, [] !== $groups);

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
        array_push($lines, ...array_values(array_unique($notes)));
        if ([] !== $filters) {
            $lines[] = 'Filters: '.implode(' · ', array_map(static fn (TableFilter $filter): string => $filter->label, $filters));
        }
        foreach ($filters as $at => $filter) {
            if ($leftOut[$at] > 0) {
                $lines[] = sprintf('Left out of %s: %d %s whose cell is no %s.', $filter->label, $leftOut[$at], 1 === $leftOut[$at] ? 'row' : 'rows', TableFilter::DATE === $filter->kind ? 'date' : 'number');
            }
        }
        $lines[] = 'Rows that match: '.\count($matched);
        array_push($lines, ...$this->result($sheet, $matched, $groups, $part, $measure, $order, $limit));
        $lines[] = self::RULE;

        return implode("\n", $lines);
    }

    /** Text compared as the answer compares it: without case and with single spaces. */
    public static function folded(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }

    /** A value on one line, cut to a short length. */
    public static function shown(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        $value = '' === $value ? self::EMPTY : $value;

        return mb_strlen($value) > self::VALUE_CHARS ? mb_substr($value, 0, self::VALUE_CHARS).'…' : $value;
    }

    private function dateOrder(mixed $raw): ?string
    {
        if (null === $raw || '' === $raw) {
            return null;
        }
        if (!\is_string($raw) || !\in_array($raw, TableDates::ORDERS, true)) {
            throw new TableQueryRefused('Pass "date_order" as day_first or month_first. Nothing was computed.');
        }

        return $raw;
    }

    /**
     * @param list<list<string>> $rows
     * @param list<string>       $notes what the answer says about how dates were read
     *
     * @return list<TableFilter>
     */
    private function filters(TableSheet $sheet, array $rows, mixed $raw, ?string $asked, array &$notes): array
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
                throw new TableQueryRefused(sprintf('The filter on "%s" needs a value; for blank cells use the operator empty or not_empty. Nothing was computed.', self::named($sheet, $index)));
            }
            $out[] = $this->filter($sheet, $rows, $index, $op, trim($value ?? ''), $asked, $notes);
        }

        return $out;
    }

    /**
     * @param list<list<string>> $rows
     * @param list<string>       $notes
     */
    private function filter(TableSheet $sheet, array $rows, int $index, string $op, string $value, ?string $asked, array &$notes): TableFilter
    {
        $name = self::named($sheet, $index);
        $label = $name.' '.$op.(\in_array($op, self::NO_VALUE, true) ? '' : ' '.self::shown($value));
        $ordered = \in_array($op, self::ORDERED, true);
        if (!$ordered && '=' !== $op && '!=' !== $op) {
            return new TableFilter($index, $op, $value, TableFilter::TEXT, $label);
        }
        $cells = self::cells($rows, $index);
        $dates = TableDates::ofColumn($cells, $asked);
        if (self::isDateColumn($cells, $dates)) {
            $this->readable($name, $cells, $dates, $notes);
            $key = 1 === preg_match(self::DATE_PREFIX, $value) ? $value : $dates->key($value);
            if (null === $key && $dates->needsOrder($value)) {
                throw new TableQueryRefused(sprintf('"%s" could be the day or the month first. Write it as YYYY-MM-DD. Nothing was computed.', self::shown($value)));
            }
            if (null !== $key) {
                return new TableFilter($index, $op, $key, TableFilter::DATE, $label, dates: $dates);
            }
            if ($ordered) {
                throw new TableQueryRefused(sprintf('Column "%s" holds dates, and "%s" is no date. Write it as YYYY-MM-DD. Nothing was computed.', $name, self::shown($value)));
            }

            return new TableFilter($index, $op, $value, TableFilter::TEXT, $label);
        }
        if (!$ordered) {
            return new TableFilter($index, $op, $value, TableFilter::TEXT, $label);
        }
        $number = TableNumbers::read($value)[0] ?? null;
        if (null !== $number) {
            return new TableFilter($index, $op, $value, TableFilter::NUMBER, $label, number: $number);
        }
        $key = TableDates::plain()->key($value);
        if (null !== $key) {
            return new TableFilter($index, $op, $key, TableFilter::DATE, $label, dates: $dates);
        }
        if (TableDates::plain()->needsOrder($value)) {
            throw new TableQueryRefused(sprintf('"%s" could be the day or the month first. Write it as YYYY-MM-DD. Nothing was computed.', self::shown($value)));
        }
        $order = TableTextOrder::of($name, $value, $cells);

        return new TableFilter($index, $op, $value, TableFilter::ORDERED_TEXT, $label.$order->words(), order: $order);
    }

    /**
     * A date column is always grouped by its dates, by day unless date_part says otherwise, so one day written two ways is one group.
     *
     * @param list<list<string>> $rows
     * @param list<string>       $notes
     *
     * @return array{list<array{int, TableDates|null}>, string|null} the group columns, each with its dates when it is a date column, and the part of the date they are grouped by
     */
    private function groups(TableSheet $sheet, array $rows, mixed $raw, mixed $part, ?string $asked, array &$notes): array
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
        if (null !== $part && '' !== $part && (!\is_string($part) || !\in_array($part, TableDates::PARTS, true))) {
            throw new TableQueryRefused(sprintf('Pass "date_part" as one of: %s. Nothing was computed.', implode(' ', TableDates::PARTS)));
        }
        $named = \is_string($part) && '' !== $part;
        $part = $named ? $part : 'day';
        $out = [];
        $dated = false;
        foreach ($raw as $name) {
            $index = $this->column($sheet, $name);
            $cells = self::cells($rows, $index);
            $dates = TableDates::ofColumn($cells, $asked);
            if (!self::isDateColumn($cells, $dates)) {
                $out[] = [$index, null];
                continue;
            }
            $this->readable(self::named($sheet, $index), $cells, $dates, $notes);
            $out[] = [$index, $dates];
            $dated = true;
        }
        if ($named && !$dated) {
            throw new TableQueryRefused('"date_part" needs a date column in "group_by". Nothing was computed.');
        }

        return [$out, $dated ? $part : null];
    }

    /**
     * @param list<list<string>> $rows
     * @param list<string>       $notes
     */
    private function measure(TableSheet $sheet, array $rows, mixed $raw, mixed $column, ?string $asked, array &$notes): TableMeasure
    {
        $measure = null === $raw || '' === $raw ? 'count' : (\is_string($raw) ? strtolower(trim($raw)) : '');
        if (!\in_array($measure, self::MEASURES, true)) {
            throw new TableQueryRefused(sprintf('Unknown measure "%s". Use one of: %s. Nothing was computed.', self::shown(\is_string($raw) ? $raw : ''), implode(' ', self::MEASURES)));
        }
        if ('count' === $measure) {
            return new TableMeasure($measure, null, '');
        }
        if (null === self::scalar($column)) {
            throw new TableQueryRefused(sprintf('%s needs the name of a column in "column". Nothing was computed.', $measure));
        }
        $index = $this->column($sheet, $column);
        $name = self::named($sheet, $index);
        $cells = self::cells($rows, $index);
        $dates = TableDates::ofColumn($cells, $asked);
        if (!self::isDateColumn($cells, $dates)) {
            return new TableMeasure($measure, $index, $name);
        }
        if (!\in_array($measure, TableMeasure::ON_DATES, true)) {
            throw new TableQueryRefused(sprintf('Column "%s" holds dates; %s needs numbers. Use min, max, median, count or count_distinct on it, or run_code. Nothing was computed.', $name, $measure));
        }
        $this->readable($name, $cells, $dates, $notes);

        return new TableMeasure($measure, $index, $name, $dates);
    }

    /** @return array{string|null, int} the order of the groups by their result (null: the usual order), and how many are shown */
    private function cut(mixed $order, mixed $limit, bool $grouped): array
    {
        if (null !== $order && '' !== $order && (!\is_string($order) || !\in_array(strtolower($order), self::ORDERS, true))) {
            throw new TableQueryRefused('Pass "order" as desc or asc. Nothing was computed.');
        }
        if (null !== $limit && '' !== $limit && (!is_numeric($limit) || (int) $limit < 1 || (int) $limit > self::MAX_GROUPS || (float) $limit !== (float) (int) $limit)) {
            throw new TableQueryRefused(sprintf('Pass "limit" as a whole number from 1 to %d. Nothing was computed.', self::MAX_GROUPS));
        }
        if (!$grouped && ((null !== $order && '' !== $order) || (null !== $limit && '' !== $limit))) {
            throw new TableQueryRefused('"order" and "limit" sort groups: pass "group_by" too. Nothing was computed.');
        }

        return [\is_string($order) && '' !== $order ? strtolower($order) : null, null === $limit || '' === $limit ? self::MAX_GROUPS : (int) $limit];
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
     * Every date of the column can be read, and the answer says how when that took a choice.
     *
     * @param list<string> $cells
     * @param list<string> $notes
     */
    private function readable(string $name, array $cells, TableDates $dates, array &$notes): void
    {
        if ($dates->conflicts()) {
            throw new TableQueryRefused(sprintf('In column "%s" %s, so its dates cannot be read. Nothing was computed. Say so.', $name, $dates->why));
        }
        foreach ($cells as $cell) {
            if ($dates->needsOrder($cell)) {
                throw new TableQueryRefused(sprintf('Column "%s" writes dates like "%s", and no cell shows whether the day or the month comes first. Ask the person, then pass date_order day_first or month_first. Nothing was computed.', $name, self::shown($cell)));
            }
        }
        if ('' !== $dates->why) {
            $notes[] = sprintf('Dates in %s: %s.', $name, $dates->why);
        }
    }

    /**
     * @param list<string>      $row
     * @param list<TableFilter> $filters
     * @param array<int, int>   $leftOut rows left out per filter, because their cell could not be compared
     */
    private function passes(array $row, array $filters, array &$leftOut): bool
    {
        foreach ($filters as $at => $filter) {
            $passes = $filter->passes($row[$filter->index] ?? '');
            if (null === $passes) {
                ++$leftOut[$at];

                return false;
            }
            if (!$passes) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<list<string>>                $matched
     * @param list<array{int, TableDates|null}> $groups
     *
     * @return list<string>
     */
    private function result(TableSheet $sheet, array $matched, array $groups, ?string $part, TableMeasure $measure, ?string $order, int $limit): array
    {
        $decimals = $measure->hasDecimals($matched);
        $unit = $measure->unit($matched);
        $note = '' === $unit ? [sprintf('The cells of %s write no currency or unit: give these numbers without one.', $measure->name)] : [];
        if ([] === $groups) {
            return 'count' === $measure->measure ? [] : [$measure->title().': '.$measure->of($matched, $decimals)[1], ...$note];
        }
        $computed = $this->computed($matched, $groups, $part, $measure, $decimals);
        usort($computed, fn (array $a, array $b): int => $this->groupOrder($a, $b, $part, $order));

        $names = implode(' and ', array_map(static fn (array $group): string => (null !== $group[1] ? $part.' of ' : '').self::named($sheet, $group[0]), $groups));
        $lines = ['' === $measure->title() ? 'Rows that match, by '.$names.':' : $measure->title().', by '.$names.':'];
        [$shown, $tied] = $this->shownGroups($computed, $order, $limit);
        $all = \count($matched);
        foreach ($shown as $group) {
            $share = 'count' === $measure->measure && $all > 0 ? sprintf(' (%s %%)', number_format($group['rows'] * 100 / $all, 1, '.', '')) : '';
            $lines[] = '- '.$group['label'].': '.$group['text'].$share;
        }
        if (\count($shown) < \count($computed)) {
            $lines[] = null === $order
                ? sprintf('The first %d of %d groups are shown.', \count($shown), \count($computed))
                : sprintf('Shown: the %s %d of %d groups.', 'desc' === $order ? 'highest' : 'lowest', \count($shown), \count($computed));
        }
        if ($tied > 0) {
            $lines[] = sprintf('%d more %s the same result as the last one shown and %s not listed.', $tied, 1 === $tied ? 'group has' : 'groups have', 1 === $tied ? 'is' : 'are');
        } elseif (\count($shown) > $limit) {
            $lines[] = sprintf('%d groups share the last place, so all of them are shown.', \count($shown) - $limit + 1);
        }

        return [...$lines, ...$note];
    }

    /**
     * The matching rows by group, each with its result. A group is named as its first row writes it.
     *
     * @param list<list<string>>                $matched
     * @param list<array{int, TableDates|null}> $groups
     *
     * @return list<Group>
     */
    private function computed(array $matched, array $groups, ?string $part, TableMeasure $measure, bool $decimals): array
    {
        $rows = [];
        $labels = [];
        foreach ($matched as $row) {
            $values = array_map(static fn (array $group): string => self::groupValue($row[$group[0]] ?? '', $group[1], $part), $groups);
            $key = implode(self::BETWEEN_VALUES, array_map(self::folded(...), $values));
            $rows[$key][] = $row;
            $labels[$key] ??= implode(' · ', array_map(self::shown(...), $values));
        }
        $out = [];
        foreach ($rows as $key => $of) {
            [$value, $text] = $measure->of($of, $decimals);
            $out[] = ['label' => $labels[$key], 'value' => $value, 'text' => $text, 'rows' => \count($of)];
        }

        return $out;
    }

    /**
     * @param Group $a
     * @param Group $b
     */
    private function groupOrder(array $a, array $b, ?string $part, ?string $order): int
    {
        if (null !== $order) {
            [$left, $right] = [$a['value'], $b['value']];
            if (null === $left || null === $right) {
                return [null === $left, $a['label']] <=> [null === $right, $b['label']];
            }

            return ['desc' === $order ? $right <=> $left : $left <=> $right, $a['label']] <=> [0, $b['label']];
        }
        if (null !== $part) {
            return self::chronological($a['label'], $part) <=> self::chronological($b['label'], $part);
        }

        return [$b['rows'], $a['label']] <=> [$a['rows'], $b['label']];
    }

    /**
     * The groups to show: the first $limit, and every group that ties with the
     * last of them while the list stays within MAX_GROUPS. A tie too long to
     * list (every ID of a column once) is counted instead.
     *
     * @param list<Group> $computed in order
     *
     * @return array{list<Group>, int} the groups shown, and how many that tie with the last are not
     */
    private function shownGroups(array $computed, ?string $order, int $limit): array
    {
        $shown = \array_slice($computed, 0, $limit);
        if (null === $order || \count($computed) <= $limit) {
            return [$shown, 0];
        }
        $last = $computed[$limit - 1]['value'];
        $ties = 0;
        while (isset($computed[$limit + $ties]) && $computed[$limit + $ties]['value'] === $last) {
            ++$ties;
        }
        if ($limit + $ties > self::MAX_GROUPS) {
            return [$shown, $ties];
        }

        return [\array_slice($computed, 0, $limit + $ties), 0];
    }

    private static function groupValue(string $cell, ?TableDates $dates, ?string $part): string
    {
        if (null === $dates || null === $part) {
            return $cell;
        }
        $key = $dates->key($cell);

        return null === $key ? ('' === trim($cell) ? self::EMPTY : self::NO_DATE) : TableDates::part($key, $part);
    }

    /** @return array{int, string} weekdays from Monday, other parts as their key, a group without a date last */
    private static function chronological(string $key, string $part): array
    {
        $pieces = explode(' · ', $key);
        $last = [] !== array_intersect($pieces, [self::NO_DATE, self::EMPTY]) ? 1 : 0;
        if ('weekday' === $part) {
            $key = strtr($key, array_combine(TableDates::WEEKDAYS, array_map(static fn (int $at): string => (string) $at, range(1, 7))));
        }

        return [$last, $key];
    }

    /**
     * A column holds dates when most of its filled cells are dates (or dates like 01/06/2026 waiting for their order).
     *
     * @param list<string> $cells
     */
    private static function isDateColumn(array $cells, TableDates $dates): bool
    {
        $filled = 0;
        $read = 0;
        foreach ($cells as $cell) {
            if ('' === trim($cell)) {
                continue;
            }
            ++$filled;
            if (null === TableNumbers::read($cell) && (null !== $dates->key($cell) || $dates->needsOrder($cell))) {
                ++$read;
            }
        }

        return $read > 0 && $read * 2 > $filled;
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return list<string>
     */
    private static function cells(array $rows, int $index): array
    {
        return array_map(static fn (array $row): string => $row[$index] ?? '', $rows);
    }

    /** A column name on one line, cut like a value: it comes from the file too. */
    private static function named(TableSheet $sheet, int $index): string
    {
        return self::shown($sheet->columns[$index]);
    }

    /** A model may send a number or true/false where the text of a cell is meant. */
    private static function scalar(mixed $value): ?string
    {
        if (\is_int($value) || \is_float($value)) {
            return (string) $value;
        }
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return \is_string($value) && '' !== trim($value) ? $value : null;
    }
}
