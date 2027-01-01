<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Model;

use App\Service\Document\Model\CellInsertion;
use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\ChartModel;
use App\Service\Document\Model\SheetModel;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Model\StyleModel;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CellInsertionTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: string}> the formula, and what it is after a row 3, a column B, and on another sheet after the row */
    public static function formulas(): iterable
    {
        yield 'cells and ranges' => ['SUM(A1:A5)+$B$3', 'SUM(A1:A6)+$B$4', 'SUM(A1:A5)+$C$3', 'SUM(A1:A5)+$B$3'];
        yield 'whole columns and rows' => ['SUM(B:B)+SUM(2:4)', 'SUM(B:B)+SUM(2:5)', 'SUM(C:C)+SUM(2:4)', 'SUM(B:B)+SUM(2:4)'];
        yield 'another sheet' => ["SUM('2027'!B3:B4)", "SUM('2027'!B4:B5)", "SUM('2027'!C3:C4)", "SUM('2027'!B4:B5)"];
        yield 'a sheet of another file' => ['[1]Ext!B3+B3', '[1]Ext!B3+B4', '[1]Ext!B3+C3', '[1]Ext!B3+B3'];
        yield 'text that looks like a cell' => ['"B3"&B3&"XFD1048576"', '"B3"&B4&"XFD1048576"', '"B3"&C3&"XFD1048576"', '"B3"&B3&"XFD1048576"'];
        yield 'functions with a number in their name' => ['LOG10(B3)', 'LOG10(B4)', 'LOG10(C3)', 'LOG10(B3)'];
        yield 'the last row and column' => ['SUM(A3:$XFD$1048576)', 'SUM(A4:$XFD$1048576)', 'SUM(A3:$XFD$1048576)', 'SUM(A3:$XFD$1048576)'];
        yield 'a number as big as the last row' => ['B3*1048576', 'B4*1048576', 'C3*1048576', 'B3*1048576'];
    }

    #[DataProvider('formulas')]
    public function testAFormulaNamesTheSameCellsAsBefore(string $formula, string $row, string $column, string $elsewhere): void
    {
        self::assertSame($row, CellInsertion::row('2027', 3)->formula($formula, '2027'));
        self::assertSame($column, CellInsertion::column('2027', 2)->formula($formula, '2027'));
        self::assertSame($elsewhere, CellInsertion::row('2027', 3)->formula($formula, 'Sheet1'));
    }

    public function testWhatTheModelKnowsMovesAlong(): void
    {
        $style = new StyleModel(bold: true);
        $model = new SpreadsheetModel([
            new SheetModel('Costs', ['A1' => new CellModel('Item'), 'B3' => new CellModel(5, 'number', null, '0.00', $style), 'B4' => new CellModel(5, 'number', '=SUM(B2:B3)')], [new ChartModel('c', 'bar', 'x', 'A2:A3', 'B2:B3', 'D5')]),
            new SheetModel('Other', ['B3' => new CellModel(1, 'number', 'Costs!B4')]),
        ]);

        $model->insert(CellInsertion::row('Costs', 3));

        [$costs, $other] = $model->sheets;
        self::assertSame(['A1', 'B4', 'B5'], array_keys($costs->cells));
        self::assertSame([5, '0.00', $style], [$costs->getCell('B4')?->value, $costs->getCell('B4')->numberFormat, $costs->getCell('B4')->style]);
        self::assertSame('=SUM(B2:B4)', $costs->getCell('B5')?->formula);
        self::assertSame(['A2:A4', 'B2:B4', 'D6'], [$costs->charts[0]->categoriesRange, $costs->charts[0]->valuesRange, $costs->charts[0]->anchor]);
        self::assertSame('Costs!B5', $other->getCell('B3')?->formula);
        self::assertCount(1, $model->insertions);
    }

    /** Nothing is moved before it is sure that everything has room. */
    #[TestWith(['A1048576', true])]
    #[TestWith(['XFD1', false])]
    public function testNothingIsPushedOverTheEdge(string $last, bool $isRow): void
    {
        $insertion = $isRow ? CellInsertion::row('S', 1) : CellInsertion::column('S', 1);
        $model = new SpreadsheetModel([new SheetModel('S', ['A1' => new CellModel('a'), $last => new CellModel('b')])]);
        try {
            $model->insert($insertion);
            self::fail('There is no room.');
        } catch (SpreadsheetException) {
            self::assertSame(['A1', $last], array_keys($model->sheets[0]->cells));
            self::assertSame([], $model->insertions);
        }

        $model->sheets[0]->cells[$last] = new CellModel('');
        $model->insert($insertion);
        self::assertSame([$isRow ? 'A2' : 'B1'], array_keys($model->sheets[0]->cells), 'An empty cell with a look makes room.');
    }

    public function testRangesReachToTheEdgeAsBefore(): void
    {
        self::assertSame('A2:C1048576 B5', CellInsertion::row('S', 1)->moved('A1:C1048576 B4'));
        self::assertSame('B1:XFD1048576', CellInsertion::column('S', 1)->moved('A1:XFD1048576'));
    }
}
