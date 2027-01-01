<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;

/**
 * The tables of an .xlsx and the cells they stand for: `Stock[Count]` in a
 * formula is `$B$2:$B$9`. Our own model knows no tables, so its formulas name
 * the cells. The library that calculates finds the tables of some programs only.
 *
 * Nothing is calculated here. The names of the columns come from the table.
 *
 * @phpstan-type Table array{sheet: string, left: int, top: int, right: int, bottom: int, first: int, last: int, columns: list<string>}
 */
final readonly class TableNames
{
    /** In quotes there is a text or the name of a sheet. Behind a `!` or a `]` there is the table of another file. */
    private const TEXT_OR_TABLE = '/"(?:[^"]++|"")*+"|\'(?:[^\']++|\'\')*+\'|(?<![\p{L}\p{N}._\\\\!\]])(?<table>[\p{L}_\\\\][\p{L}\p{N}._]*+)(?<part>\[(?:[^\[\]\']++|\'.|(?&part))*+\])/su';
    private const PART = '/\[((?:[^\[\]\']++|\'.)*+)\]/su';

    /**
     * @param array<string, Table> $tables by the name in small letters; `first` and `last` are the lines between the headings and the totals
     */
    private function __construct(private array $tables)
    {
    }

    /** Without any table for every other kind of file. */
    public static function of(string $absolutePath): self
    {
        $package = WorkbookPackage::open($absolutePath);
        $tables = [];
        foreach ($package?->sheets() ?? [] as $sheet => $part) {
            foreach ($package->related($part, 'table') as $table) {
                try {
                    $tables += self::read($package, (string) $sheet, $table);
                } catch (NotInFileException|SpreadsheetException) {
                    // A table nobody can read is one a formula cannot call.
                    continue;
                }
            }
        }

        return new self($tables);
    }

    /**
     * @param string $sheet   where the formula stands
     * @param string $address its cell, which says what "this row" is
     *
     * @return string the formula with cells in the place of tables; a table that is not there stays as it is called
     */
    public function resolve(string $formula, string $sheet, string $address): string
    {
        if ([] === $this->tables || !str_contains($formula, '[')) {
            return $formula;
        }
        $row = Coordinate::indexesFromString($address)[1];

        return preg_replace_callback(self::TEXT_OR_TABLE, function (array $found) use ($sheet, $row): string {
            $table = $this->tables[mb_strtolower($found['table'] ?? '')] ?? null;
            $cells = null === $table ? null : self::cellsOf($table, $found['part'] ?? '', $row);
            if (null === $table || null === $cells) {
                return $found[0];
            }

            return 0 === strcasecmp($table['sheet'], $sheet) ? $cells : "'".str_replace("'", "''", $table['sheet'])."'!".$cells;
        }, $formula) ?? $formula;
    }

    /** @return array<string, Table> */
    private static function read(WorkbookPackage $package, string $sheet, string $part): array
    {
        $root = $package->part($part)->documentElement ?? throw new NotInFileException('A table of the file is empty');
        [[$left, $top], [$right, $bottom]] = Coordinate::rangeBoundaries($root->getAttribute('ref'));
        $columns = array_map(static fn (\DOMElement $column): string => self::plain($column->getAttribute('name')), $package->elements($part, 'tableColumn'));
        $name = $root->getAttribute('displayName') ?: $root->getAttribute('name');

        return [mb_strtolower($name) => [
            'sheet' => $sheet,
            'left' => (int) $left,
            'top' => (int) $top,
            'right' => (int) $right,
            'bottom' => (int) $bottom,
            'first' => (int) $top + ('0' === $root->getAttribute('headerRowCount') ? 0 : 1),
            'last' => (int) $bottom - (int) $root->getAttribute('totalsRowCount'),
            'columns' => $columns,
        ]];
    }

    /** @param Table $table */
    private static function cellsOf(array $table, string $part, int $row): ?string
    {
        $inner = trim(substr($part, 1, -1));
        $isThisRow = str_starts_with($inner, '@');
        $inner = $isThisRow ? trim(substr($inner, 1)) : $inner;
        // A single name needs no brackets of its own.
        $inner = str_starts_with($inner, '[') ? $inner : '['.$inner.']';
        preg_match_all(self::PART, $inner, $names);
        $columns = $lines = [];
        foreach ($names[1] as $name) {
            if (0 === strcasecmp('#this row', $name)) {
                $isThisRow = true;
            } elseif (str_starts_with($name, '#')) {
                $lines[] = self::lines($table, strtolower($name));
            } elseif ('' !== $name) {
                $column = array_search(self::plain((string) preg_replace('/\'(.)/su', '$1', $name)), $table['columns'], true);
                $columns[] = false === $column ? null : $table['left'] + $column;
            }
        }
        if ($isThisRow) {
            $lines = [$row >= $table['first'] && $row <= $table['last'] ? [$row, $row] : null];
        } elseif ([] === $lines) {
            $lines = [self::lines($table, '#data')];
        }
        // Two columns are the first and the last of some. Two apart have no single range.
        $isRange = substr_count((string) preg_replace(self::PART, '', $inner), ':') === max(0, \count($columns) - 1);
        $columns = [] === $columns ? [$table['left'], $table['right']] : $columns;
        if (!$isRange || \count($columns) > 2 || \in_array(null, [...$lines, ...$columns], true)) {
            return null;
        }
        $at = static fn (int $column, int $line): string => '$'.Coordinate::stringFromColumnIndex($column).($isThisRow ? '' : '$').$line;
        $from = $at(min($columns), min(array_column($lines, 0)));
        $to = $at(max($columns), max(array_column($lines, 1)));

        return $from === $to ? $from : $from.':'.$to;
    }

    /**
     * @param Table $table
     *
     * @return array{int, int}|null the first and the last line; null when the table has no such line
     */
    private static function lines(array $table, string $which): ?array
    {
        $lines = match ($which) {
            '#all' => [$table['top'], $table['bottom']],
            '#data' => [$table['first'], $table['last']],
            '#headers' => [$table['top'], $table['first'] - 1],
            '#totals' => [$table['last'] + 1, $table['bottom']],
            default => null,
        };

        return null === $lines || $lines[0] > $lines[1] ? null : $lines;
    }

    /** A name as people compare it: a line break is written in two ways, and capitals make no difference. */
    private static function plain(string $name): string
    {
        $name = (string) preg_replace_callback('/_x([0-9a-f]{4})_/i', static fn (array $sign): string => mb_chr((int) hexdec($sign[1]), 'UTF-8') ?: '', $name);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }
}
