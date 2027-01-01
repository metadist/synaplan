<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Tool;

use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\StyleModel;
use App\Service\Document\Tool\AddColumnTool;
use App\Service\Document\Tool\AddRowTool;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\ReadRangeTool;
use App\Service\Document\Tool\SetCellsTool;
use App\Service\Document\Tool\SetCellStyleTool;
use App\Service\Document\Tool\SetFormulaTool;
use App\Service\Document\Tool\SortRangeTool;
use PHPUnit\Framework\TestCase;

final class SpreadsheetToolsTest extends TestCase
{
    public function testSetCellsUpdatesAndReadRangeReturnsThem(): void
    {
        $session = DocumentSession::empty('xlsx', 'book.xlsx');
        $set = (new SetCellsTool())->execute($session, [
            'sheet' => 'Sheet1',
            'cells' => [
                ['address' => 'A1', 'value' => 'Name'],
                ['address' => 'B1', 'value' => 10],
            ],
        ]);
        self::assertTrue($set->ok);
        self::assertTrue($set->mutates);

        $read = (new ReadRangeTool())->execute($session, ['sheet' => 'Sheet1', 'range' => 'A1:B1']);
        self::assertTrue($read->ok);
        self::assertFalse($read->mutates);
        $payload = json_decode($read->message, true);
        self::assertIsArray($payload);
        self::assertSame('Name', $payload['A1']['value']);
        self::assertSame(10, $payload['B1']['value']);
    }

    public function testUnknownSheetAndInvalidRangeAreErrors(): void
    {
        $session = DocumentSession::empty('xlsx');
        $unknown = (new ReadRangeTool())->execute($session, ['sheet' => 'Nope', 'range' => 'A1']);
        self::assertFalse($unknown->ok);
        self::assertSame('processing.documentStepUnknownSheet', $unknown->labelKey);

        $invalid = (new ReadRangeTool())->execute($session, ['sheet' => 'Sheet1', 'range' => 'not-a-range']);
        self::assertFalse($invalid->ok);
        self::assertSame('processing.documentStepInvalidRange', $invalid->labelKey);
    }

    /** What models send: numbers and days as text, and a formula in the place of a value. */
    public function testAValueIsStoredAsWhatItIs(): void
    {
        $session = DocumentSession::empty('xlsx');
        $sheet = $session->spreadsheet()?->sheet('Sheet1');
        self::assertNotNull($sheet);
        $sheet->setCell('B9', new CellModel(7, 'number', '=A1*2', '0.00', new StyleModel(bold: true)));

        $result = (new SetCellsTool())->execute($session, ['sheet' => 'Sheet1', 'cells' => [
            ['address' => 'a1', 'value' => '12.5'],
            ['address' => 'A2', 'value' => '01069'],
            ['address' => 'A3', 'value' => '12', 'type' => 'string'],
            ['address' => 'A4', 'value' => true],
            ['address' => 'A5', 'value' => '2027-01-31', 'type' => 'date'],
            ['address' => 'A6', 'value' => '=A1*2'],
            ['address' => 'A7', 'formula' => '=A1*3', 'value' => 1],
            ['address' => 'B9', 'value' => 3],
        ]]);

        self::assertTrue($result->ok, $result->message);
        self::assertSame(
            [['12.5', 'number', null], ['01069', 'string', null], ['12', 'string', null], [true, 'bool', null], ['2027-01-31', 'string', null], [null, 'number', '=A1*2'], [null, 'number', '=A1*3'], [3, 'number', null]],
            array_map(static fn (string $at): array => [$sheet->getCell($at)?->value, $sheet->getCell($at)?->type, $sheet->getCell($at)?->formula], ['A1', 'A2', 'A3', 'A4', 'A5', 'A6', 'A7', 'B9']),
        );
        self::assertSame('yyyy-mm-dd', $sheet->getCell('A5')?->numberFormat);
        self::assertSame(['0.00', true], [$sheet->getCell('B9')?->numberFormat, $sheet->getCell('B9')?->style?->bold], 'The new value takes the place of the formula, not of its look.');
    }

    public function testAFormulaNobodyCanReadChangesNothing(): void
    {
        $session = DocumentSession::empty('xlsx');
        $cells = [['address' => 'A1', 'value' => 1], ['address' => 'A2', 'value' => '=ROUND(A1;2)']];

        $result = (new SetCellsTool())->execute($session, ['sheet' => 'Sheet1', 'cells' => $cells]);
        self::assertFalse($result->ok);
        self::assertStringStartsWith('A2: Separate the arguments', $result->message);
        self::assertSame([], $session->spreadsheet()?->sheet('Sheet1')?->cells);
        self::assertFalse((new SetFormulaTool())->execute($session, ['sheet' => 'Sheet1', 'address' => 'A1', 'formula' => '=SUM(A2'])->ok);
    }

    public function testALookSaysOnlyWhatWasAskedFor(): void
    {
        $session = DocumentSession::empty('xlsx');
        $style = new SetCellStyleTool();
        self::assertTrue($style->execute($session, ['sheet' => 'Sheet1', 'range' => 'A1:A1', 'bold' => true, 'fill' => 'fff2cc'])->ok);
        self::assertTrue($style->execute($session, ['sheet' => 'Sheet1', 'range' => 'A1:A1', 'align' => 'Right', 'bold' => false])->ok);

        $look = $session->spreadsheet()?->sheet('Sheet1')?->getCell('A1')?->style;
        self::assertSame([false, null, 'fff2cc', null, 'right'], [$look?->bold, $look?->italic, $look?->fill, $look?->color, $look?->align]);
        foreach (['yellow', '#FFF', 7] as $color) {
            self::assertFalse($style->execute($session, ['sheet' => 'Sheet1', 'range' => 'A1:A1', 'color' => $color])->ok);
        }
    }

    public function testADayIsReadAsADay(): void
    {
        $session = DocumentSession::empty('xlsx');
        $session->spreadsheet()?->sheet('Sheet1')?->setCell('A1', new CellModel(46418, 'number', null, 'dd.mm.yyyy'));

        $read = json_decode((new ReadRangeTool())->execute($session, ['sheet' => 'Sheet1', 'range' => 'A1:A1'])->message, true);

        self::assertSame('2027-01-31', $read['A1']['value'] ?? null);
    }

    public function testASortedFormulaCountsWithItsOwnRow(): void
    {
        $session = DocumentSession::empty('xlsx');
        $sheet = $session->spreadsheet()?->sheet('Sheet1');
        self::assertNotNull($sheet);
        foreach ([1 => 9, 2 => 4] as $row => $value) {
            $sheet->setCell('A'.$row, new CellModel($value, 'number'));
            $sheet->setCell('B'.$row, new CellModel(null, 'number', '=A'.$row.'*$C$1'));
        }

        self::assertTrue((new SortRangeTool())->execute($session, ['sheet' => 'Sheet1', 'range' => 'A1:B2', 'column' => 'A'])->ok);

        self::assertSame([4, '=A1*$C$1', 9, '=A2*$C$1'], [$sheet->getCell('A1')?->value, $sheet->getCell('B1')?->formula, $sheet->getCell('A2')?->value, $sheet->getCell('B2')?->formula]);
    }

    public function testThereIsNoRoomBehindTheLastRow(): void
    {
        $session = DocumentSession::empty('xlsx');
        $session->spreadsheet()?->sheet('Sheet1')?->setCell('XFD1048576', new CellModel('end'));

        self::assertStringContainsString('no room', (new AddRowTool())->execute($session, ['sheet' => 'Sheet1', 'row' => 2])->message);
        self::assertStringContainsString('no room', (new AddColumnTool())->execute($session, ['sheet' => 'Sheet1', 'column' => 'B'])->message);
    }

    public function testSortRangeOrdersRowsAndIgnoresMissingCells(): void
    {
        $session = DocumentSession::empty('xlsx');
        $sheet = $session->spreadsheet()?->sheet('Sheet1');
        self::assertNotNull($sheet);
        $sheet->setCell('A1', new CellModel('b', 'string'));
        $sheet->setCell('A2', new CellModel('a', 'string'));
        $result = (new SortRangeTool())->execute($session, [
            'sheet' => 'Sheet1',
            'range' => 'A1:A2',
            'column' => 'A',
        ]);
        self::assertTrue($result->ok);
        self::assertSame('a', $sheet->getCell('A1')?->value);
        self::assertSame('b', $sheet->getCell('A2')?->value);
    }
}
