<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Render;

use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\ChartModel;
use App\Service\Document\Model\SheetModel;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Render\DocumentRenderer;
use App\Service\Document\Render\DocxRenderer;
use App\Service\Document\Render\PptxRendererAdapter;
use App\Service\Document\Render\XlsxRenderer;
use App\Service\File\Office\FormulaProcess;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DocumentRendererTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/renderer-'.bin2hex(random_bytes(4)).'.xlsx';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->path.'*') ?: [] as $file) {
            unlink($file);
        }
    }

    public function testAWorkbookHoldsTheResultsOfItsFormulas(): void
    {
        $sheet = $this->render(new SheetModel('Größe', [
            'A1' => new CellModel(1200.5, 'number', null, '#,##0.00'),
            'A2' => new CellModel(null, 'number', '=A1*2'),
        ], [new ChartModel('c', 'bar', 'Chart', 'A1:A1', 'A1:A2')]));

        self::assertSame('=A1*2', $sheet->getCell('A2')->getValue());
        self::assertSame(2401, $sheet->getCell('A2')->getOldCalculatedValue());
        self::assertCount(1, $sheet->getChartCollection());
        self::assertStringContainsString('fullCalcOnLoad="0"', $this->workbookXml());
    }

    /**
     * @return iterable<string, array{SheetModel}>
     */
    public static function workbooksThatBreakTheLimit(): iterable
    {
        $cell = new CellModel(1, 'number');
        yield 'a formula' => [new SheetModel('S', ['A1' => $cell, 'A2' => new CellModel(null, 'number', '=SUM(SEQUENCE(1048576,200))')])];
        yield 'the range of a chart' => [new SheetModel('S', ['A1' => $cell], [new ChartModel('c', 'bar', 'Chart', 'A1', 'A1+SUM(SEQUENCE(1048576,200))')])];
    }

    /** The program that opens the file calculates it then. */
    #[DataProvider('workbooksThatBreakTheLimit')]
    public function testAWorkbookThatBreaksTheLimitIsWrittenWithoutResults(SheetModel $model): void
    {
        $sheet = $this->render($model);

        self::assertEquals(1, $sheet->getCell('A1')->getValue());
        self::assertNull($sheet->getCell('A2')->getOldCalculatedValue());
        self::assertStringContainsString('fullCalcOnLoad="1" forceFullCalc="0"', $this->workbookXml());
        self::assertSame([$this->path], glob($this->path.'*'));
    }

    public function testAWorkbookWithAnInvalidFormulaIsNotWritten(): void
    {
        try {
            $this->render(new SheetModel('S', ['A1' => new CellModel(null, 'number', '=SUM(B1:B2')]));
            self::fail('The invalid formula was written.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('S!A1', $e->getMessage());
        }
        self::assertSame([], glob($this->path.'*'));
    }

    /** The result counts, which nobody knows before the workbook is calculated. */
    public function testTheResultOfAFormulaFitsIntoItsColumn(): void
    {
        $sheet = $this->render(new SheetModel('S', ['A1' => new CellModel(1_234, 'number'), 'B1' => new CellModel(null, 'number', '=A1*1000000', '#,##0.00 "EUR"'), 'C1' => new CellModel('2026-05-04', 'string', null, 'yyyy-mm-dd')]));

        self::assertSame([-1.0, 23.0, 13.0], array_map(static fn (string $column): float => $sheet->getColumnDimension($column)->getWidth(), ['A', 'B', 'C']));
    }

    public function testASheetMayHaveAnyName(): void
    {
        self::assertSame('Größe und Preis der Teile 2026', $this->render(new SheetModel("'Größe und Preis der Teile 2026' (neu)", ['A1' => new CellModel('x')]))->getTitle());
    }

    /** The same cell of several sheets: Excel can add them up, the library cannot. */
    public function testAFormulaOnlyExcelKnowsIsLeftToExcel(): void
    {
        $sheet = $this->render(new SheetModel('S', ['A1' => new CellModel(1, 'number'), 'A2' => new CellModel(null, 'number', '=SUM(S:S!A1)')]));

        self::assertSame(['=SUM(S:S!A1)', null], [$sheet->getCell('A2')->getValue(), $sheet->getCell('A2')->getOldCalculatedValue()]);
        self::assertStringContainsString('fullCalcOnLoad="1"', $this->workbookXml());
    }

    /** The name of the other file is not in the new one, and Excel would take it for damaged. */
    public function testAFormulaAboutAnotherFileIsItsLastResult(): void
    {
        $sheet = $this->render(new SheetModel('S', [
            'A1' => new CellModel(12.5, 'number', '=[1]Prices!B2', '0.00'),
            'A2' => new CellModel('Bolt', 'string', "='[1]Price list'!A2"),
            'A3' => new CellModel(25, 'number', '=A1*2'),
        ]));

        self::assertSame([12.5, 'Bolt', '=A1*2', 25], [$sheet->getCell('A1')->getValue(), $sheet->getCell('A2')->getValue(), $sheet->getCell('A3')->getValue(), $sheet->getCell('A3')->getOldCalculatedValue()]);
    }

    /** `fullCalcOnLoad` makes Excel ask to save a file that nobody changed. */
    public function testAWorkbookWithoutFormulasAsksForNoCalculation(): void
    {
        $this->render(new SheetModel('S', ['A1' => new CellModel('x')]));

        self::assertStringContainsString('fullCalcOnLoad="0"', $this->workbookXml());
    }

    private function render(SheetModel $sheet): Worksheet
    {
        $logger = new NullLogger();
        $renderer = new DocumentRenderer(new XlsxRenderer(), new DocxRenderer(), $this->createStub(PptxRendererAdapter::class), new FormulaProcess($logger));
        $renderer->render(new SpreadsheetModel([$sheet], $sheet->name), $this->path);

        return (new XlsxReader())->setIncludeCharts(true)->load($this->path)->getActiveSheet();
    }

    private function workbookXml(): string
    {
        return (string) file_get_contents('zip://'.$this->path.'#xl/workbook.xml');
    }
}
