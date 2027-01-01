<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\InFile;

use App\Service\Document\Import\SpreadsheetImporter;
use App\Service\Document\InFile\NotInFileException;
use App\Service\Document\InFile\Workbook;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Tool\AddChartTool;
use App\Service\Document\Tool\AddColumnTool;
use App\Service\Document\Tool\AddRowTool;
use App\Service\Document\Tool\AddSheetTool;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\DocumentToolInterface;
use App\Service\Document\Tool\SetCellsTool;
use App\Service\Document\Tool\SetCellStyleTool;
use App\Service\Document\Tool\SetNumberFormatTool;
use App\Service\Document\Tool\SortRangeTool;
use App\Service\File\Office\FormulaProcess;
use App\Tests\Support\WorkbookFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The change of a model ends up in the cells of the file the person uploaded. */
final class WorkbookTest extends TestCase
{
    private const OFFER = 'xl/worksheets/sheet1.xml';
    private const STOCK = 'xl/worksheets/sheet2.xml';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/workbook-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    public function testOnlyTheCellAndTheResultsChange(): void
    {
        $before = self::parts($path = WorkbookFixture::create($this->dir));
        $after = $this->changed($path, [[new SetCellsTool(), ['sheet' => 'Offer 2027', 'cells' => [['address' => 'C5', 'value' => 50]]]]]);

        self::assertSame('<c r="C5" s="6"><v>50</v></c>', self::cell($after, 'C5'), 'It keeps its look.');
        self::assertSame('<c r="C7" s="4"><f>SUM(C4:C6)</f><v>180</v></c>', self::cell($after, 'C7'));
        self::assertSame('<c r="D5" s="6"><f t="shared" si="0"/><v>60</v></c>', self::cell($after, 'D5'));
        self::assertSame('<c r="D1"><f>\'Offer 2027\'!D7</f><v>216</v></c>', self::cell($after, 'D1', self::STOCK), 'A formula on another sheet.');
        self::assertStringContainsString('fullCalcOnLoad="1"', $after['xl/workbook.xml']);
        // A list of the cells to calculate that names a wrong one counts as damage. Excel writes a new one.
        self::assertArrayNotHasKey('xl/calcChain.xml', $after);
        self::assertStringNotContainsString('calcChain', $after['[Content_Types].xml'].$after['xl/_rels/workbook.xml.rels']);
        $touched = ['[Content_Types].xml', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', self::OFFER, self::STOCK, 'xl/calcChain.xml'];
        self::assertSame(array_diff_key($before, array_flip($touched)), array_diff_key($after, array_flip($touched)));
    }

    public function testWhatTheModelCannotReadStays(): void
    {
        $path = WorkbookFixture::create($this->dir);
        $after = $this->changed($path, [[new SetCellsTool(), ['sheet' => '2027', 'cells' => [['address' => 'F9', 'value' => 'New & <old>']]]]]);

        self::assertSame(self::parts($path)[self::OFFER], $after[self::OFFER]);
        self::assertSame('<c r="F9" t="inlineStr"><is><t xml:space="preserve">New &amp; &lt;old&gt;</t></is></c>', self::cell($after, 'F9', self::STOCK));
        self::assertStringContainsString('<row r="9">', $after[self::STOCK]);
    }

    /** The first of several cells with one formula holds it for all of them. */
    public function testTheOthersKeepTheirFormulaWhenTheFirstIsOverwritten(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [[new SetCellsTool(), ['sheet' => 'Offer 2027', 'cells' => [['address' => 'D4', 'value' => 1]]]]]);

        self::assertSame('<c r="D4" s="4"><v>1</v></c>', self::cell($after, 'D4'));
        self::assertSame('<c r="D5" s="6"><f>C5*1.2</f><v>24</v></c>', self::cell($after, 'D5'));
        self::assertSame('<c r="D6" s="4"><f>C6*1.2</f><v>36</v></c>', self::cell($after, 'D6'));
        self::assertSame('<c r="D7" s="4"><f>SUM(D4:D6)</f><v>61</v></c>', self::cell($after, 'D7'));
    }

    public function testARowPushesDownEverythingThatPointsBehindIt(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [
            [new AddRowTool(), ['sheet' => 'Offer 2027', 'row' => 6]],
            [new SetCellsTool(), ['sheet' => 'Offer 2027', 'cells' => [
                ['address' => 'A6', 'value' => 'Glue'], ['address' => 'B6', 'value' => '2027-01-20'], ['address' => 'C6', 'value' => 10], ['address' => 'D6', 'value' => '=C6*1.2'],
            ]]],
        ]);

        self::assertSame('<c r="C6" s="6"><v>10</v></c>', self::cell($after, 'C6'), 'It looks like the row above it.');
        self::assertSame('<c r="B6" s="5"><v>46407</v></c>', self::cell($after, 'B6'), 'A day is the number the file stores it as.');
        self::assertSame('<c r="A7" t="s"><v>7</v></c>', self::cell($after, 'A7'));
        self::assertSame('<c r="C8" s="4"><f>SUM(C4:C7)</f><v>160</v></c>', self::cell($after, 'C8'));
        self::assertSame('<c r="D1"><f>\'Offer 2027\'!D8</f><v>192</v></c>', self::cell($after, 'D1', self::STOCK));
        self::assertStringContainsString("'Offer 2027'!\$D\$8", $after['xl/workbook.xml']);
        self::assertStringContainsString('\'Offer 2027\'!$D$4:$D$7', $after['xl/charts/chart1.xml']);
        self::assertStringContainsString('<xdr:row>2</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>', $after['xl/drawings/drawing1.xml']);
        self::assertStringContainsString('<xdr:row>13</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to>', $after['xl/drawings/drawing1.xml'], 'The chart reaches over the new row.');
        foreach (['<mergeCell ref="A1:D1"/>', 'sqref="C4:C7"><cfRule', '<formula>C4&gt;$C$8/2</formula>', '<dataValidation type="whole" sqref="C4:C7">', '<formula2>$C$8</formula2>'] as $part) {
            self::assertStringContainsString($part, $after[self::OFFER]);
        }
        self::assertStringContainsString('ref="C5"', $after['xl/comments1.xml'], 'The comment stands above the new row.');
        self::assertStringContainsString('ref="A1:B3"', $after['xl/tables/table1.xml']);
    }

    public function testARowGoesOnWithAColourForEverySecondRow(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [[new AddRowTool(), ['sheet' => 'Offer 2027', 'row' => 7]]]);

        self::assertSame(['<c r="C5" s="6">', '<c r="C6" s="4">', '<c r="C7" s="6"/>'], [substr(self::cell($after, 'C5'), 0, 16), substr(self::cell($after, 'C6'), 0, 16), self::cell($after, 'C7')]);
    }

    public function testARowAboveACommentTakesItAlong(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [[new AddRowTool(), ['sheet' => 'Offer 2027', 'row' => 4]]]);

        self::assertStringContainsString('ref="C6"', $after['xl/comments1.xml']);
        self::assertStringContainsString('<x:Row>5</x:Row><x:Column>2</x:Column>', $after['xl/drawings/notes.vml']);
        self::assertStringContainsString('4, 15, 5, 2, 6, 31, 9, 1', $after['xl/drawings/notes.vml']);
        self::assertSame('<c r="C4" s="4"/>', self::cell($after, 'C4'), 'Below a heading it looks like the row after it.');
        self::assertSame('<c r="D6" s="6"><f>C6*1.2</f><v>24</v></c>', self::cell($after, 'D6'), 'Each cell has its own formula now.');
    }

    public function testAColumnPushesEverythingToTheRight(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [
            [new AddColumnTool(), ['sheet' => 'Offer 2027', 'column' => 'C']],
            [new SetCellsTool(), ['sheet' => 'Offer 2027', 'cells' => [['address' => 'C3', 'value' => 'Pieces'], ['address' => 'C4', 'value' => 2]]]],
        ]);

        self::assertStringContainsString('<col min="2" max="5" width="12" customWidth="1"/>', $after[self::OFFER], 'The new column is as wide as the one on its left.');
        self::assertStringContainsString('<mergeCell ref="A1:E1"/>', $after[self::OFFER]);
        self::assertSame('<c r="C3" s="2" t="inlineStr"><is><t xml:space="preserve">Pieces</t></is></c>', self::cell($after, 'C3'));
        self::assertSame('<c r="E4" s="4"><f>D4*1.2</f><v>120</v></c>', self::cell($after, 'E4'));
        self::assertSame('<c r="D1"><f>\'Offer 2027\'!E7</f><v>180</v></c>', self::cell($after, 'D1', self::STOCK));
        self::assertStringContainsString('<x:Column>3</x:Column>', $after['xl/drawings/notes.vml']);
        self::assertStringContainsString('<xdr:col>6</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>2</xdr:row>', $after['xl/drawings/drawing1.xml']);
    }

    public function testATableGrowsWithItsRowsAndColumns(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [
            [new AddColumnTool(), ['sheet' => '2027', 'column' => 'B']],
            [new SetCellsTool(), ['sheet' => '2027', 'cells' => [['address' => 'A4', 'value' => 'Ring'], ['address' => 'C4', 'value' => 5]]]],
        ], grown: '2027!E2');

        self::assertStringContainsString('ref="A1:C4"><autoFilter ref="A1:C4"/><tableColumns count="3"><tableColumn id="1" name="Part"/><tableColumn id="3" name="Column1"/><tableColumn id="2" name="Count"/></tableColumns>', $after['xl/tables/table1.xml']);
        self::assertStringContainsString('Column1', self::cell($after, 'B1', self::STOCK), 'The name of a column of a table stands in its first line.');
        self::assertSame('<c r="E2"><f>SUM(Stock[Count])</f><v>35</v></c>', self::cell($after, 'E2', self::STOCK));
    }

    public function testTheNameOfATableColumnFollowsItsCell(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [[new SetCellsTool(), ['sheet' => '2027', 'cells' => [['address' => 'A1', 'value' => 'Piece']]]]]);

        self::assertStringContainsString('<tableColumn id="1" name="Piece"/>', $after['xl/tables/table1.xml']);
    }

    public function testAFilterStaysAtItsColumn(): void
    {
        $filter = '<autoFilter ref="A1:B3"><filterColumn colId="1"><filters><filter val="10"/></filters></filterColumn></autoFilter>';
        $parts = ['xl/tables/table1.xml' => WorkbookFixture::table(filter: $filter)];

        $inside = $this->changed(WorkbookFixture::create($this->dir, $parts), [[new AddColumnTool(), ['sheet' => '2027', 'column' => 'B']]]);
        self::assertStringContainsString('<autoFilter ref="A1:C3"><filterColumn colId="2">', $inside['xl/tables/table1.xml']);
        $before = $this->changed(WorkbookFixture::create($this->dir, $parts), [[new AddColumnTool(), ['sheet' => '2027', 'column' => 'A']]]);
        self::assertStringContainsString('<autoFilter ref="B1:C3"><filterColumn colId="1">', $before['xl/tables/table1.xml']);
    }

    /** A rule for a whole column must not end below the last row: Excel calls the file damaged then. */
    public function testWhatReachesToTheEdgeStillDoes(): void
    {
        $cells = '<row r="1"><c r="A1"><v>1</v></c><c r="XFD1" s="1"/></row><row r="1048576" s="1" customFormat="1"><c r="A1048576" s="1"/></row>';
        $around = '<conditionalFormatting sqref="A1:A1048576 B2:XFD3"><cfRule type="expression" priority="1"><formula>$A$1048576&gt;1</formula></cfRule></conditionalFormatting>';
        $sheet = str_replace('<col min="2" max="4" width="12" customWidth="1"/>', '<col min="2" max="16383" width="12"/><col min="16384" max="16384" width="3"/>', WorkbookFixture::offer($cells, $around));
        $parts = [self::OFFER => $sheet];

        $row = $this->changed(WorkbookFixture::create($this->dir, $parts), [[new AddRowTool(), ['sheet' => 'Offer 2027', 'row' => 1]]]);
        self::assertStringContainsString('sqref="A2:A1048576 B3:XFD4"', $row[self::OFFER]);
        self::assertStringContainsString('<formula>$A$1048576&gt;1</formula>', $row[self::OFFER]);
        self::assertStringNotContainsString('1048577', $row[self::OFFER]);
        self::assertStringNotContainsString('<row r="1048576"', $row[self::OFFER]);

        $column = $this->changed(WorkbookFixture::create($this->dir, $parts), [[new AddColumnTool(), ['sheet' => 'Offer 2027', 'column' => 'A']]]);
        self::assertStringContainsString('sqref="B1:B1048576 C2:XFD3"', $column[self::OFFER]);
        self::assertStringContainsString('<col min="3" max="16384" width="12"/></cols>', $column[self::OFFER]);
        self::assertStringNotContainsString('XFE', $column[self::OFFER]);
        self::assertStringNotContainsString('<c r="XFD1"', $column[self::OFFER]);
    }

    /** Some programs write the cells one after the other and do not say where they are. */
    public function testCellsWithoutAnAddressStandOneBehindTheOther(): void
    {
        $cells = '<row><c><v>1</v></c><c><v>2</v></c></row><row r="4"><c r="B4"><v>3</v></c><c><v>4</v></c></row><row><c><v>5</v></c></row>';
        $after = $this->changed(WorkbookFixture::create($this->dir, [self::OFFER => WorkbookFixture::offer($cells)]), [[new SetCellsTool(), ['sheet' => 'Offer 2027', 'cells' => [['address' => 'B1', 'value' => 20], ['address' => 'C4', 'value' => 40], ['address' => 'A5', 'value' => 50]]]]]);

        self::assertStringContainsString('<row r="1"><c r="A1"><v>1</v></c><c r="B1"><v>20</v></c></row><row r="4"><c r="B4"><v>3</v></c><c r="C4"><v>40</v></c></row><row r="5"><c r="A5"><v>50</v></c></row>', $after[self::OFFER]);
    }

    public function testALookIsAddedAndNoOtherCellChanges(): void
    {
        $path = WorkbookFixture::create($this->dir);
        $after = $this->changed($path, [
            [new SetCellStyleTool(), ['sheet' => 'Offer 2027', 'range' => 'C5:C5', 'bold' => true, 'fill' => '#FFF2CC', 'align' => 'right']],
            [new SetNumberFormatTool(), ['sheet' => 'Offer 2027', 'range' => 'C4:C4', 'format' => '0.0']],
        ]);

        $was = new \SimpleXMLElement(self::parts($path)['xl/styles.xml']);
        $is = new \SimpleXMLElement($after['xl/styles.xml']);
        for ($number = 0; $number < 7; ++$number) {
            self::assertSame($was->cellXfs->xf[$number]->asXML(), $is->cellXfs->xf[$number]->asXML());
        }
        self::assertSame('<c r="C4" s="7"><v>100</v></c>', self::cell($after, 'C4'));
        self::assertSame('<c r="C5" s="8"><v>20</v></c>', self::cell($after, 'C5'));
        $new = $is->cellXfs->xf[8];
        self::assertSame(['165', 'right', '9'], [(string) $new['numFmtId'], (string) $new->alignment['horizontal'], (string) $is->cellXfs['count']]);
        $font = $is->fonts->font[(int) $new['fontId']];
        self::assertSame(['Georgia', '11', true], [(string) $font->name['val'], (string) $font->sz['val'], isset($font->b)], 'The font stays, it is only bold now.');
        self::assertSame('FFFFF2CC', (string) $is->fills->fill[(int) $new['fillId']]->patternFill->fgColor['rgb']);
    }

    public function testANewColumnLooksLikeTheOneBesideIt(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [[new SetCellsTool(), ['sheet' => 'Offer 2027', 'cells' => [
            ['address' => 'E3', 'value' => 'Note'], ['address' => 'E5', 'value' => 'late'], ['address' => 'A8', 'value' => 'Rest'],
        ]]]]);

        self::assertStringStartsWith('<c r="E3" s="2"', self::cell($after, 'E3'));
        self::assertStringStartsWith('<c r="E5" s="7"', self::cell($after, 'E5'));
        $note = new \SimpleXMLElement($after['xl/styles.xml'])->cellXfs->xf[7];
        self::assertSame(['3', '0'], [(string) $note['fillId'], (string) $note['numFmtId']], 'As blue as the price beside it, but no amount of money.');
        self::assertStringStartsWith('<c r="A8" t="inlineStr"', self::cell($after, 'A8'));
    }

    public function testRowsAreSortedWithTheirLooks(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [[new SortRangeTool(), ['sheet' => 'Offer 2027', 'range' => 'A4:D6', 'column' => 'C']]]);

        self::assertSame(['<c r="C4" s="4"><v>20</v></c>', '<c r="C5" s="6"><v>30</v></c>', '<c r="C6" s="4"><v>100</v></c>'], [self::cell($after, 'C4'), self::cell($after, 'C5'), self::cell($after, 'C6')]);
        self::assertSame('<c r="D4" s="4"><f>C4*1.2</f><v>24</v></c>', self::cell($after, 'D4'));
        self::assertSame('<c r="D6" s="4"><f>C6*1.2</f><v>120</v></c>', self::cell($after, 'D6'), 'The formula counts with its own row.');
    }

    public function testANewSheetComesBehindTheOthers(): void
    {
        $after = $this->changed(WorkbookFixture::create($this->dir), [
            [new AddSheetTool(), ['name' => 'Summary']],
            [new SetCellsTool(), ['sheet' => 'Summary', 'cells' => [['address' => 'A1', 'value' => "='Offer 2027'!D7*2"]]]],
        ]);

        self::assertMatchesRegularExpression('~<sheet name="2027" sheetId="4" r:id="rId2"/><sheet name="Summary" sheetId="5" r:id="(\w+)"/></sheets>~', $after['xl/workbook.xml']);
        self::assertStringContainsString('<f>\'Offer 2027\'!D7*2</f><v>360</v>', $after['xl/worksheets/sheet3.xml']);
        self::assertStringContainsString('PartName="/xl/worksheets/sheet3.xml"', $after['[Content_Types].xml']);
    }

    /** Old files from a Mac count the days from 1904. */
    public function testADayIsWrittenTheWayTheFileCounts(): void
    {
        $path = WorkbookFixture::create($this->dir, ['xl/workbook.xml' => WorkbookFixture::book('<workbookPr date1904="1"/>')]);
        $after = $this->changed($path, [[new SetCellsTool(), ['sheet' => 'Offer 2027', 'cells' => [['address' => 'B5', 'value' => '2027-01-20']]]]]);

        self::assertSame('<c r="B5" s="5"><v>44945</v></c>', self::cell($after, 'B5'));
        self::assertSame('<c r="B4" s="3"><v>46398</v></c>', self::cell($after, 'B4'));
    }

    public function testWithoutResultsEveryProgramHasToCalculate(): void
    {
        [$workbook, $model] = $this->open(WorkbookFixture::create($this->dir));
        $workbook->take($model);
        $workbook->takeResults(null);
        $workbook->saveAs($out = $this->dir.'/out.xlsx');

        self::assertSame('<c r="D5" s="6"><f t="shared" si="0"/></c>', self::cell(self::parts($out), 'D5'));
        self::assertSame('<c r="C5" s="6"><v>20</v></c>', self::cell(self::parts($out), 'C5'));
    }

    /** @return iterable<string, array{0: array<string, string|null>, 1: list<array{0: DocumentToolInterface, 1: array<string, mixed>}>}> */
    public static function whatCannotBeChangedInTheFile(): iterable
    {
        $set = static fn (string $sheet, string $address, mixed $value): array => [new SetCellsTool(), ['sheet' => $sheet, 'cells' => [['address' => $address, 'value' => $value]]]];
        $row = [new AddRowTool(), ['sheet' => 'Offer 2027', 'row' => 5]];
        $array = ['xl/worksheets/sheet1.xml' => str_replace('<f t="shared" ref="D4:D6" si="0">C4*1.2</f>', '<f t="array" ref="D4:D6">C4:C6*1.2</f>', str_replace('<f t="shared" si="0"/>', '', WorkbookFixture::offer()))];

        yield 'a chart' => [[], [[new AddChartTool(), ['sheet' => 'Offer 2027', 'type' => 'bar', 'title' => 'x', 'categoriesRange' => 'A4:A6', 'valuesRange' => 'C4:C6']]]];
        yield 'a cell of a formula for a whole range' => [$array, [$set('Offer 2027', 'D5', 1)]];
        yield 'a row through such a formula' => [$array, [$row]];
        yield 'the name of a column that a formula calls' => [[], [$set('2027', 'B1', 'Pieces')]];
        yield 'a name that another column has' => [[], [$set('2027', 'A1', 'count')]];
        yield 'a row with a pivot table on the sheet' => [[
            'xl/worksheets/_rels/sheet1.xml.rels' => WorkbookFixture::relations(['rId1' => ['drawing', '../drawings/drawing1.xml'], 'rId2' => ['vmlDrawing', '../drawings/notes.vml'], 'rId3' => ['pivotTable', '../pivotTables/pivotTable1.xml']]),
            'xl/pivotTables/pivotTable1.xml' => '<pivotTableDefinition xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>',
        ], [$row]];
        yield 'a part that is not there' => [['xl/drawings/notes.vml' => null], [$row]];
    }

    /**
     * @param array<string, string|null>                                     $parts
     * @param list<array{0: DocumentToolInterface, 1: array<string, mixed>}> $calls
     */
    #[DataProvider('whatCannotBeChangedInTheFile')]
    public function testSomeChangesNeedANewFile(array $parts, array $calls): void
    {
        [$workbook, $model] = $this->open(WorkbookFixture::create($this->dir, $parts));
        self::execute($model, $calls);

        $this->expectException(NotInFileException::class);
        $workbook->take($model);
    }

    public function testOtherFilesAreNotOpened(): void
    {
        $model = new SpreadsheetModel([]);
        $macros = WorkbookFixture::create($this->dir, ['[Content_Types].xml' => WorkbookFixture::types('application/vnd.ms-excel.sheet.macroEnabled.main+xml')]);
        file_put_contents($this->dir.'/plain.xlsx', 'a;b');

        self::assertNull(Workbook::open($macros, $model), 'What the macros do with the cells nobody knows here.');
        self::assertNull(Workbook::open($this->dir.'/plain.xlsx', $model));
        self::assertNull(Workbook::open($this->dir.'/gone.xlsx', $model));
    }

    /**
     * @param list<array{0: DocumentToolInterface, 1: array<string, mixed>}> $calls
     * @param string                                                         $grown a formula that calls a table, which has more rows in the file than in the model
     *
     * @return array<string, string> the parts of the new file
     */
    private function changed(string $path, array $calls, string $grown = ''): array
    {
        [$workbook, $model] = $this->open($path);
        self::execute($model, $calls);
        $workbook->take($model);
        $out = $this->dir.'/out.xlsx';
        $workbook->saveAs($out);
        $workbook->takeResults(new FormulaProcess(new NullLogger())->changedResults($path, $out));
        $workbook->saveAs($out);
        $read = new SpreadsheetImporter()->import($out)['model'];
        foreach ($model->sheets as $index => $sheet) {
            foreach ($sheet->cells as $address => $cell) {
                if ($grown !== $sheet->name.'!'.$address) {
                    self::assertSame(ltrim((string) $cell->formula, '='), ltrim((string) $read->sheets[$index]->getCell($address)?->formula, '='), $sheet->name.'!'.$address);
                }
            }
        }

        return self::parts($out);
    }

    /** @return array{0: Workbook, 1: SpreadsheetModel} */
    private function open(string $path): array
    {
        $model = new SpreadsheetImporter()->import($path)['model'];

        return [Workbook::open($path, $model) ?? self::fail('The file is a workbook.'), $model];
    }

    /** @param list<array{0: DocumentToolInterface, 1: array<string, mixed>}> $calls */
    private static function execute(SpreadsheetModel $model, array $calls): void
    {
        $session = new DocumentSession($model, 7, 'offer.xlsx');
        foreach ($calls as [$tool, $input]) {
            $result = $tool->execute($session, $input);
            self::assertTrue($result->ok, $result->message);
        }
    }

    /** @param array<string, string> $parts */
    private static function cell(array $parts, string $address, string $sheet = self::OFFER): string
    {
        return 1 === preg_match('~<c r="'.$address.'"(?:[^>]*/>|.*?</c>)~s', $parts[$sheet], $cell) ? $cell[0] : '';
    }

    /** @return array<string, string> */
    private static function parts(string $path): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $parts[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
        }
        $zip->close();
        ksort($parts);

        return $parts;
    }
}
