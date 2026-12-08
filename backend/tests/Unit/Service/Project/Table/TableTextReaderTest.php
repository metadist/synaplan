<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Table;

use App\Service\Project\Table\TableTextReader;
use PHPUnit\Framework\TestCase;

/**
 * The stored text of a file is read as a table only when every line fits
 * the columns: a count that is handed on as exact must not rest on a guess.
 */
final class TableTextReaderTest extends TestCase
{
    public function testACommaSeparatedTextIsOneTable(): void
    {
        $sheets = (new TableTextReader())->sheets("Name,Status,Food\nAnna,yes,Fish\n\nBen,no,Vegan\n");

        self::assertCount(1, $sheets);
        self::assertSame('', $sheets[0]->name);
        self::assertSame(['Name', 'Status', 'Food'], $sheets[0]->columns);
        self::assertSame([['Anna', 'yes', 'Fish'], ['Ben', 'no', 'Vegan']], $sheets[0]->rows);
    }

    public function testSemicolonsTabsAndQuotedCellsAreRead(): void
    {
        $reader = new TableTextReader();

        self::assertSame([['Anna', '1,50'], ['Ben', '2,00']], $reader->sheets("Name;Price\nAnna;1,50\nBen;2,00")[0]->rows);
        self::assertSame([['Anna', 'yes'], ['Ben', 'no']], $reader->sheets("Name\tStatus\nAnna\tyes\nBen\tno")[0]->rows);
        self::assertSame([['Albers, Anna', 'yes'], ['Brandt, Ben', 'no']], $reader->sheets("Name,Status\n\"Albers, Anna\",yes\n\"Brandt, Ben\",no")[0]->rows);
    }

    public function testCellsAreTrimmedAndUnnamedOrRepeatedColumnsGetAName(): void
    {
        $sheet = (new TableTextReader())->sheets("Name, ,Name\n Anna , a ,x\nBen,b,y")[0];

        self::assertSame(['Name', 'Column 2', 'Name (3)'], $sheet->columns);
        self::assertSame([['Anna', 'a', 'x'], ['Ben', 'b', 'y']], $sheet->rows);
    }

    public function testALineThatDoesNotFitTheColumnsMeansNoTable(): void
    {
        $reader = new TableTextReader();

        self::assertSame([], $reader->sheets("Name,Status\nAnna,yes\nBen,no,extra"));
        self::assertSame([], $reader->sheets("Dear Anna,\nthe party is on Friday, at eight.\nSee you, Ben"));
        self::assertSame([], $reader->sheets('Just one line, with a comma'));
        self::assertSame([], $reader->sheets("Name,Status\nAnna,yes"), 'one row is nothing to count');
        self::assertSame([], $reader->sheets(''));
    }

    public function testAFirstLineOfNumbersIsNotTakenForColumnNames(): void
    {
        self::assertSame([], (new TableTextReader())->sheets("1,2\n3,4\n5,6"));
    }

    public function testASpreadsheetIsReadSheetBySheet(): void
    {
        $text = "## Guests\n\n### Profile\n- Rows: 3 (row 1 = header) · Columns: 2 (A–B)\n\n"
            ."|   | A | B |\n| --- | --- | --- |\n| 1 | Name | Status |\n| 2 | Anna | yes |\n| 3 | Ben \\| Co | no |\n\n"
            ."## Budget\n\n|   | A | B |\n| --- | --- | --- |\n| 1 | Item | Cost |\n| 2 | Cake | 80 |\n| 3 | Room | =B2*5 → 400 |";

        $sheets = (new TableTextReader())->sheets($text);

        self::assertCount(2, $sheets);
        self::assertSame('Guests', $sheets[0]->name);
        self::assertSame(['Name', 'Status'], $sheets[0]->columns);
        self::assertSame([['Anna', 'yes'], ['Ben | Co', 'no']], $sheets[0]->rows);
        self::assertSame('Budget', $sheets[1]->name);
        self::assertSame([['Cake', '80'], ['Room', '400']], $sheets[1]->rows, 'a formula counts with its result');
    }

    public function testALineOfTotalsIsNotARowOfTheTable(): void
    {
        $text = "## Budget\n\n|   | A | B | C |\n| --- | --- | --- | --- |\n| 1 | Item | Cost | Twice |\n"
            ."| 2 | Cake | 80 | =SUM(B2:B2)*2 → 160 |\n| 3 | Room | 400 | =B3*2 → 800 |\n| 4 |  | =SUM(B2:B3) → 480 | =SUM(\$C\$2:\$C\$3) → 960 |";

        $sheets = (new TableTextReader())->sheets($text);

        self::assertCount(1, $sheets);
        self::assertSame([['Cake', '80', '160'], ['Room', '400', '800']], $sheets[0]->rows, 'a sum over several rows would be added a second time');
    }

    public function testASheetWhoseRowsWereCutIsNotCounted(): void
    {
        $text = "## Guests\n\n|   | A | B |\n| --- | --- | --- |\n| 1 | Name | Status |\n| 2 | Anna | yes |\n| 3 | Ben | no |\n\n_4500 more rows_";

        self::assertSame([], (new TableTextReader())->sheets($text));
    }

    public function testATextThatSaysItWasOnlyPartlyReadIsNotCounted(): void
    {
        $text = "[Reading note: 3 of 9 pages could not be read.]\n\nName,Status\nAnna,yes\nBen,no";

        self::assertSame([], (new TableTextReader())->sheets($text));
    }

    public function testAVeryLargeTextIsLeftAlone(): void
    {
        $text = "Name,Status\n".str_repeat("Anna,yes\n", TableTextReader::MAX_ROWS + 1);

        self::assertSame([], (new TableTextReader())->sheets($text));
    }
}
