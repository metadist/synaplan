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
