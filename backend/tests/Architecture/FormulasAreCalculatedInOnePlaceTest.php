<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only FormulaEngine calculates spreadsheet formulas, in the process that
 * FormulaProcess starts for it. A formula comes from a file or from a model,
 * and one that asks for too much memory ends the process it is calculated in.
 */
final class FormulasAreCalculatedInOnePlaceTest extends TestCase
{
    private const ENGINE = 'src/Service/File/Office/FormulaEngine.php';

    private const PROCESS = 'src/Service/File/Office/FormulaProcess.php';

    private const RENDERER = 'src/Service/Document/Render/XlsxRenderer.php';

    /** What calculates a cell, a chart, a filter or a whole workbook, and what reads cells and calculates them unless told not to. */
    private const CALCULATES = '/->(?:getCalculatedValue(?:String)?|getCalculatedTitle|getFormattedValue|calculateColumnWidths|calculateArrays|showHideRows|getCalculationEngine)\('
        .'|\bCalculation::|->setPreCalculateFormulas\(\s*true|[cC]hart->refresh\('
        .'|->(?:rangeToArray|rangesToArray|rangeToArrayYieldRows|namedRangeToArray)\((?!\s*[^,()]+,[^,()]+,\s*(?:calculateFormulas:\s*)?false\b)'
        .'|(?:[sS]heet(?:ByName)?(?:\([^()]*\))?|\$ws)->toArray\(/';

    /** Writing a workbook calculates its formulas, unless the writer is told not to. */
    private const WRITES = '/\bnew\s+(?:[\w\\\\]*\\\\)?(?:Xlsx|Xls|Ods|Csv|Html)(?:Writer)?\(\s*\$|\b(?:Spreadsheet)?IOFactory::createWriter\([^,()]+,\s*[\'"](?:Xlsx|Xls|Ods|Csv)\b/';

    /** Who writes a workbook, and why no formula is calculated there. */
    private const WRITERS = [
        self::RENDERER => 'setPreCalculateFormulas() gets false when there is something to calculate, except for FormulaEngine.',
        'src/Service/File/DocumentGeneratorService.php' => 'Every cell is written as an explicit string.',
        'src/Service/Widget/WidgetExportService.php' => 'Text from outside passes sanitizeCellValue().',
    ];

    public function testOnlyTheEngineCalculates(): void
    {
        $calculating = $writing = $usingTheEngine = $askingForResults = [];
        foreach ($this->sources() as $file => $source) {
            if (str_contains($source, 'PhpOffice\PhpSpreadsheet')) {
                if (1 === preg_match(self::CALCULATES, $source)) {
                    $calculating[] = $file;
                }
                if (1 === preg_match(self::WRITES, $source)) {
                    $writing[] = $file;
                }
            }
            if (1 === preg_match('/\bnew FormulaEngine\b|\b(?:private|protected|public|readonly) FormulaEngine \$/', $source)) {
                $usingTheEngine[] = $file;
            }
            if (1 === preg_match('/\bwithResults:|->readSpreadsheet\(/', $source)) {
                $askingForResults[] = $file;
            }
        }

        $advice = 'Let FormulaProcess do what calculates formulas, or read the stored result with getOldCalculatedValue().';
        self::assertSame([self::ENGINE], $calculating, $advice);
        self::assertSame([], $usingTheEngine, 'Only bin/spreadsheet-formulas.php uses FormulaEngine. Use FormulaProcess.');
        self::assertSame([self::ENGINE], $askingForResults, 'Use StructuredTextExtractor::extract() to read a spreadsheet and DocumentRenderer to write one.');
        self::assertSame(array_keys(self::WRITERS), $writing, 'A new writer of workbooks calculates what it writes. Use DocumentRenderer, or say here why there is no formula.');
        self::assertStringContainsString('spreadsheet-formulas.php', $this->sources()[self::PROCESS]);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function code(): iterable
    {
        yield 'a cell' => ['$cell->getCalculatedValue()', true];
        yield 'a cell as text' => ['$cell->getFormattedValue()', true];
        yield 'a range, by default' => ["\$sheet->rangeToArray('A1:B2')", true];
        yield 'a range' => ['$sheet->rangeToArray($range, null, true, false)', true];
        yield 'a range with stored results' => ['$sheet->rangeToArray($range, null, false, false, false, oldCalculatedValue: true)', false];
        yield 'a whole sheet' => ['$workbook->getActiveSheet()->toArray()', true];
        yield 'the engine of the library' => ['Calculation::getInstance($workbook)', true];
        yield 'a writer that is told to' => ['$writer->setPreCalculateFormulas(true)', true];
        yield 'ranges' => ["\$sheet->rangesToArray('A1:B2,D1')", true];
        yield 'a range, row by row' => ["\$sheet->rangeToArrayYieldRows('A1:B2')", true];
        yield 'a sheet by its number' => ['$workbook->getSheet(0)->toArray()', true];
        yield 'a sheet with a short name' => ['$ws->toArray()', true];
        yield 'a chart' => ['$chart->refresh()', true];
        yield 'a filter' => ['$sheet->getAutoFilter()->showHideRows()', true];
        yield 'a stored result' => ['$cell->getOldCalculatedValue()', false];
        yield 'another object' => ['$model->toArray()', false];
    }

    #[DataProvider('code')]
    public function testTheSearchKnowsTheWaysToCalculate(string $code, bool $calculates): void
    {
        self::assertSame($calculates, 1 === preg_match(self::CALCULATES, $code));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function writers(): iterable
    {
        yield 'a writer' => ['new Xlsx($workbook)', true];
        yield 'a writer with an alias' => ['new XlsxWriter($workbook)', true];
        yield 'a writer with its namespace' => ['new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($workbook)', true];
        yield 'a writer with a part of its namespace' => ['new Writer\Xls($workbook)', true];
        yield 'the factory' => ["IOFactory::createWriter(\$workbook, 'Xlsx')", true];
        yield 'a reader' => ['new Xlsx()', false];
        yield 'a text document' => ["IOFactory::createWriter(\$phpWord, 'Word2007')", false];
    }

    #[DataProvider('writers')]
    public function testTheSearchKnowsTheWaysToWrite(string $code, bool $writes): void
    {
        self::assertSame($writes, 1 === preg_match(self::WRITES, $code));
    }

    /**
     * @return array<string, string> the code of the application and of the plugins, by file
     */
    private function sources(): array
    {
        $sources = [];
        $backend = \dirname(__DIR__, 2);
        foreach ([$backend.'/src', $backend.'/../plugins', '/plugins'] as $root) {
            if (!is_dir($root)) {
                continue;
            }
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ('php' === $file->getExtension()) {
                    $sources[str_replace($backend.'/', '', $file->getPathname())] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        ksort($sources);

        return $sources;
    }
}
