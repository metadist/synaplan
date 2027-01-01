<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File\Office;

use App\Service\File\Office\FormulaProcess;
use App\Tests\Support\WorkbookFixture;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class FormulaProcessTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/formulas-'.bin2hex(random_bytes(4)).'.xlsx';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testEveryKindOfResultIsRead(): void
    {
        $text = $this->textOf(['=1+1', '=1/8', '="0"&"12"', '=1/0', '=UPPER("ä")', '=IF(1=1,"","x")', '=SUM(A1:A2'], warnings: 0);

        foreach (['=1+1 → 2 |', '=1/8 → 0.125 |', '="0"&"12" → 012 |', '=1/0 → #DIV/0! |', '=UPPER("ä") → Ä |', '=IF(1=1,"","x") |', '=SUM(A1:A2 |'] as $cell) {
            self::assertStringContainsString($cell, $text);
        }
    }

    public function testAnInvalidFormulaDoesNotKeepTheResultInTheFile(): void
    {
        self::assertStringContainsString('| 1 | =SUM(A1:A2 |', $this->textOf(['=SUM(A1:A2'], warnings: 0, stored: '<v>0</v>'));
    }

    /** The library knows no AGGREGATE. The text of that formula must not become a value for others. */
    public function testAFormulaWithoutAResultIsNoValueForOthers(): void
    {
        $text = $this->textOf(['=AGGREGATE(9,6,C1:C2)', '=A1&"EUR"'], warnings: 0);

        self::assertStringContainsString('| 1 | =AGGREGATE(9,6,C1:C2) |', $text);
        self::assertStringContainsString('| 2 | =A1&"EUR" → EUR |', $text);
    }

    public function testAFormulaThatBreaksTheLimitIsLoggedAndTheFileIsRead(): void
    {
        $text = $this->textOf(['=1+1', '=SUM(SEQUENCE(1048576,200))'], warnings: 1);

        self::assertStringContainsString('| 1 | =1+1 |', $text);
        self::assertStringContainsString('| 2 | =SUM(SEQUENCE(1048576,200)) |', $text);
    }

    /** A file keeps the results of the program that wrote it, other than those the change is about. */
    public function testOnlyTheResultsThatAreNewAreTold(): void
    {
        $formulas = ['=C1*2', '=C2*2', '=A1&" EUR"', '=C1/0'];
        $before = $this->path.'.before.xlsx';
        $this->write($formulas, '<v>7</v>', [1, 5]);
        rename($this->path, $before);
        $this->write($formulas, '<v>7</v>', [3, 5]);
        try {
            self::assertSame(['Worksheet' => ['A1' => 6, 'A3' => '6 EUR']], (new FormulaProcess($this->loggerThatExpects(0)))->changedResults($before, $this->path));
        } finally {
            unlink($before);
        }
    }

    /** The library knows no AGGREGATE and takes the old result for it. Whatever hangs on that has no result we could store. */
    public function testAResultThatHangsOnAnUnknownFunctionIsLeftToTheProgramThatOpensTheFile(): void
    {
        $this->write(['=AGGREGATE(9,6,C1:C2)', '=A1*2', '=IF(A1>5,"yes","no")', '=C1+C2', '=[1]Prices!B2', '=[1]Prices!B2*C1'], '<v>7</v>', [1, 5]);

        self::assertSame(
            ['Worksheet' => ['A1' => null, 'A2' => null, 'A3' => null, 'A6' => null]],
            (new FormulaProcess($this->loggerThatExpects(0)))->changedResults($this->path, $this->path),
        );
    }

    /** The library finds the tables of some programs only. The text keeps the formula as the file has it. */
    public function testAFormulaThatCallsATableHasAResult(): void
    {
        $cells = '<row r="1"><c r="A1"><v>1</v></c></row><row r="2"><c r="B2"><v>10</v></c><c r="D2"><f>SUM(Stock[Count])</f></c></row><row r="3"><c r="B3"><v>25</v></c><c r="D3"><f>Stock[@Count]*D2</f></c></row>';
        rename(WorkbookFixture::create(dirname($this->path), ['xl/worksheets/sheet2.xml' => WorkbookFixture::stock($cells)]), $this->path);
        $text = (new FormulaProcess($this->loggerThatExpects(0)))->text($this->path, 'xlsx', 500);

        self::assertStringContainsString('| =SUM(Stock[Count]) → 35 |', $text);
        self::assertStringContainsString('| =Stock[@Count]*D2 → 875 |', $text);
    }

    public function testWithoutAResultTheFileIsStillThere(): void
    {
        $this->write(['=C1'], '<v>7</v>', [1]);

        self::assertNull((new FormulaProcess($this->loggerThatExpects(1)))->changedResults($this->path.'.gone', $this->path));
    }

    public function testAFileThatCannotBeReadSaysWhy(): void
    {
        file_put_contents($this->path, 'no workbook');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(basename($this->path));

        (new FormulaProcess($this->loggerThatExpects(0)))->text($this->path, 'xlsx', 500);
    }

    /**
     * @param list<string> $formulas
     */
    private function textOf(array $formulas, int $warnings, string $stored = ''): string
    {
        $this->write($formulas, $stored);

        return (new FormulaProcess($this->loggerThatExpects($warnings)))->text($this->path, 'xlsx', 500);
    }

    /**
     * @param list<string> $formulas column A
     * @param string       $stored   what the file holds as the result of each
     * @param list<int>    $numbers  column C
     */
    private function write(array $formulas, string $stored, array $numbers = []): void
    {
        $spreadsheet = new Spreadsheet();
        foreach ($numbers as $index => $number) {
            $spreadsheet->getActiveSheet()->setCellValue('C'.($index + 1), $number);
        }
        foreach ($formulas as $index => $formula) {
            $spreadsheet->getActiveSheet()->setCellValue('A'.($index + 1), $formula);
        }
        (new Xlsx($spreadsheet))->setPreCalculateFormulas(false)->save($this->path);
        $zip = new \ZipArchive();
        $zip->open($this->path);
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('</f>', '</f>'.$stored, (string) $zip->getFromName('xl/worksheets/sheet1.xml')));
        $zip->close();
    }

    private function loggerThatExpects(int $warnings): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($warnings))->method('warning');

        return $logger;
    }
}
