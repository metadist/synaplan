<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Export;

use App\Service\Project\Export\ProjectExportCsv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Cells written to become a formula, or to move the cells behind them. */
final class ProjectExportAttackCsvTest extends TestCase
{
    /**
     * @return iterable<string, array{0: list<string>}>
     */
    public static function formulasBehindASemicolon(): iterable
    {
        yield 'in the first column' => [['x;=1+1;y', 'Mr Blue']];
        yield 'in a later column' => [['Order', 'Mr Blue;=1+1;y']];
        yield 'after a line break' => [['Grey tiles', "Cheaper\n=1+1;y"]];
    }

    /**
     * A spreadsheet takes the list separator of the system, and in German that is a semicolon: opened with a
     * double click, a cell ends where a title or a name has one.
     *
     * @param list<string> $cells
     */
    #[DataProvider('formulasBehindASemicolon')]
    public function testNoCellIsAFormulaWhereASemicolonSeparatesCells(array $cells): void
    {
        $formulas = array_filter(
            array_merge(...$this->read([$cells], ';')),
            static fn (?string $cell): bool => 1 === preg_match('/^[=+\-@\t\r]/', (string) $cell),
        );

        self::assertSame([], array_values($formulas));
    }

    public function testACellCannotMoveTheCellsBehindIt(): void
    {
        $rows = [
            ['Order","done","2026-12-01', 'Mr Blue'],
            ['"', '""'],
            ["one\r\ntwo\rthree\nfour", "a\0b"],
            [",,,\t;", '\\"'],
            ["\u{FEFF}title", "'"],
        ];

        self::assertSame([["\u{FEFF}title", 'person'], ...$rows], $this->read($rows, ','));
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return list<list<string|null>> what a reader with this separator makes of them, with the header row
     */
    private function read(array $rows, string $separator): array
    {
        $csv = new ProjectExportCsv(['title', 'person']);
        array_walk($rows, $csv->row(...));
        rewind($csv->stream());
        $read = [];
        while (false !== $row = fgetcsv($csv->stream(), null, $separator, '"', '')) {
            $read[] = $row;
        }

        return $read;
    }
}
