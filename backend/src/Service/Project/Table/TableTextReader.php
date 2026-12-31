<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

use App\Service\File\ReadingNote;

/**
 * Reads the stored text of a file as tables, or as none.
 *
 * Two shapes are known: the text of a spreadsheet as the library writes it
 * (a `## Sheet` heading and a table whose first column is the row number),
 * and plain separated text (comma, semicolon, tab). The numbers counted from
 * a table are handed on as exact, so a text is a table only when every line
 * fits the columns. A text that was read in part, a sheet whose rows were
 * cut, and a text beyond the size limits give nothing.
 */
final class TableTextReader
{
    public const MAX_ROWS = 50_000;
    public const MAX_COLUMNS = 40;
    public const MAX_BYTES = 4_000_000;

    private const SEPARATORS = [',', ';', "\t"];
    private const MIN_ROWS = 2;
    private const SHEET_HEAD = '/^\|\s*\|\s*A\s*\|/';
    private const ROWS_CUT = '/^_\d+ more rows_$/';
    private const FORMULA = '/^=.* → (.*)$/su';
    /** A formula over cells of more than one row, as a line of totals has it. */
    private const OVER_ROWS = '/\|\s*=[^|]*?\$?[A-Z]{1,3}\$?(\d+):\$?[A-Z]{1,3}\$?(\d+)[^|]*? → /u';

    /**
     * @param bool $separated whether the text may be plain separated text (a file kept as text, not a document)
     *
     * @return list<TableSheet>
     */
    public function sheets(string $text, bool $separated = true): array
    {
        if ('' === trim($text) || \strlen($text) > self::MAX_BYTES || ReadingNote::isPartial($text) || ReadingNote::isUncalculated($text)) {
            return [];
        }
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        foreach ($lines as $line) {
            if (1 === preg_match(self::SHEET_HEAD, $line)) {
                return $this->spreadsheet($lines);
            }
        }
        if (!$separated) {
            return [];
        }
        $sheet = $this->separated(array_values(array_filter($lines, static fn (string $line): bool => '' !== trim($line))));

        return null === $sheet ? [] : [$sheet];
    }

    /** Whether the text holds a sheet whose rows were cut. */
    public static function isCut(string $text): bool
    {
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
            if (1 === preg_match(self::ROWS_CUT, trim($line))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $lines the non-empty lines
     */
    private function separated(array $lines): ?TableSheet
    {
        if (\count($lines) < self::MIN_ROWS + 1 || \count($lines) > self::MAX_ROWS + 1) {
            return null;
        }
        $best = null;
        foreach (self::SEPARATORS as $separator) {
            $rows = $this->split($lines, $separator);
            if (null !== $rows && (null === $best || \count($rows[0]) > \count($best[0]))) {
                $best = $rows;
            }
        }
        if (null === $best) {
            return null;
        }

        return $this->sheet('', array_shift($best), $best);
    }

    /**
     * Every line cut at the separator, or null when the lines do not all have the same cells.
     *
     * @param list<string> $lines
     *
     * @return list<list<string>>|null
     */
    private function split(array $lines, string $separator): ?array
    {
        $width = null;
        $rows = [];
        foreach ($lines as $line) {
            $cells = array_map(static fn (?string $cell): string => trim((string) $cell), str_getcsv($line, $separator, '"', ''));
            $width ??= \count($cells);
            if ($width < 2 || $width > self::MAX_COLUMNS || \count($cells) !== $width) {
                return null;
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /**
     * @param list<string> $lines
     *
     * @return list<TableSheet>
     */
    private function spreadsheet(array $lines): array
    {
        /** @var list<array{string, list<list<string>>, bool}> $found name, numbered rows, whether rows were cut */
        $found = [];
        $at = -1;
        foreach ($lines as $line) {
            $line = trim($line);
            if (str_starts_with($line, '## ')) {
                $found[++$at] = [trim(substr($line, 3)), [], false];
                continue;
            }
            if ($at < 0) {
                $found[++$at] = ['', [], false];
            }
            if (1 === preg_match(self::ROWS_CUT, $line)) {
                $found[$at][2] = true;
            } elseif (str_starts_with($line, '|')) {
                $cells = self::cells($line);
                // The heading line and the rule below it carry no row number.
                // A line of totals is not a row of the table: counted, it would double every sum.
                if (ctype_digit($cells[0] ?? '') && !self::totals($line)) {
                    $found[$at][1][] = \array_slice($cells, 1);
                }
            }
        }

        $sheets = [];
        foreach ($found as [$name, $rows, $cut]) {
            $names = array_shift($rows);
            $sheet = $cut || null === $names ? null : $this->sheet($name, $names, $rows);
            if (null !== $sheet) {
                $sheets[] = $sheet;
            }
        }

        return $sheets;
    }

    /** Whether a line holds a formula that adds up or counts over several rows. */
    private static function totals(string $line): bool
    {
        if (preg_match_all(self::OVER_ROWS, $line, $matches, \PREG_SET_ORDER) < 1) {
            return false;
        }
        foreach ($matches as $match) {
            if ($match[1] !== $match[2]) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cells of one line of a written table: cut at each bar that is not escaped.
     *
     * @return list<string>
     */
    private static function cells(string $line): array
    {
        $parts = preg_split('/(?<!\\\\)\|/', $line) ?: [];
        $parts = \array_slice($parts, 1, -1);

        return array_map(static function (string $cell): string {
            $cell = trim(str_replace('\\|', '|', $cell));

            return 1 === preg_match(self::FORMULA, $cell, $match) ? trim($match[1]) : $cell;
        }, $parts);
    }

    /**
     * @param list<string>       $names the first row
     * @param list<list<string>> $rows
     */
    private function sheet(string $name, array $names, array $rows): ?TableSheet
    {
        $width = \count($names);
        if ($width < 2 || $width > self::MAX_COLUMNS || \count($rows) < self::MIN_ROWS || \count($rows) > self::MAX_ROWS || '' === end($names)) {
            return null;
        }
        $columns = [];
        foreach ($names as $index => $column) {
            // A first row of numbers is data, not names: such a table has no names to count by.
            if (is_numeric($column)) {
                return null;
            }
            $column = '' === $column ? 'Column '.($index + 1) : $column;
            $columns[] = \in_array($column, $columns, true) ? $column.' ('.($index + 1).')' : $column;
        }
        foreach ($rows as $row) {
            if (\count($row) !== $width) {
                return null;
            }
        }

        return new TableSheet($name, $columns, $rows);
    }
}
