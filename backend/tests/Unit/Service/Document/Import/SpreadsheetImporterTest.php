<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Import;

use App\Service\Document\Import\SpreadsheetImporter;
use App\Service\Document\Model\SpreadsheetModel;
use App\Tests\Support\WorkbookFixture;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SpreadsheetImporterTest extends TestCase
{
    /** A cell with a bold word is an object to the library. The model is stored as JSON, which has no such object. */
    public function testTextWithFormattingInsideACellKeepsItsWords(): void
    {
        $text = new RichText();
        $text->createText('Total ');
        $text->createTextRun('2026')->getFont()?->setBold(true);
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->setCellValue('A1', $text)->setCellValue('A2', '=1+1');
        $path = sys_get_temp_dir().'/importer-'.bin2hex(random_bytes(4)).'.xlsx';

        try {
            (new Xlsx($spreadsheet))->save($path);
            $model = (new SpreadsheetImporter())->import($path)['model'];
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $stored = self::stored($model);
        self::assertSame('Total 2026', $stored->sheets[0]->getCell('A1')->value);
        self::assertSame('=1+1', $stored->sheets[0]->getCell('A2')->formula);
        self::assertSame(2, $stored->sheets[0]->getCell('A2')->value);
    }

    public function testAPictureInACellIsNoText(): void
    {
        $path = sys_get_temp_dir().'/importer-'.bin2hex(random_bytes(4));
        $spreadsheet = new Spreadsheet();
        try {
            imagepng(imagecreatetruecolor(4, 4), $path.'.png');
            $spreadsheet->getActiveSheet()->setCellValue('A1', (new Drawing())->setPath($path.'.png'))->setCellValue('A2', 'Bolt');
            (new Xlsx($spreadsheet))->save($path.'.xlsx');
            $sheet = self::stored((new SpreadsheetImporter())->import($path.'.xlsx')['model'])->sheets[0];
        } finally {
            array_map(unlink(...), glob($path.'.*') ?: []);
        }

        self::assertSame([null, 'Bolt'], [$sheet->getCell('A1')?->value, $sheet->getCell('A2')?->value]);
    }

    /** What an old Excel for the Mac wrote counts the days from 1904. The day is the same one. */
    public function testADayIsTheSameInAFileOfAnOldMac(): void
    {
        $cells = '<row r="1"><c r="A1" s="3"><v>44956</v></c><c r="B1" s="4"><v>44956</v></c></row>';
        $old = $this->read(['xl/workbook.xml' => WorkbookFixture::book('<workbookPr date1904="1"/>'), 'xl/worksheets/sheet1.xml' => WorkbookFixture::offer($cells)]);

        self::assertSame([46418, 44956], [$old->sheets[0]->getCell('A1')?->value, $old->sheets[0]->getCell('B1')?->value], 'Only the day is counted again, not the price.');
    }

    /** Somebody gave the last row of the sheet a look. That does not make it a million rows long. */
    public function testALookAtTheEndOfTheSheetIsOneCell(): void
    {
        $model = $this->read(['xl/worksheets/sheet1.xml' => WorkbookFixture::offer('<row r="1"><c r="A1"><v>1</v></c></row><row r="1048576"><c r="XFD1048576" s="2"/></row>', '<pageMargins left="0.7" right="0.7" top="0.7" bottom="0.7" header="0.3" footer="0.3"/>')]);

        self::assertSame(['A1', 'XFD1048576'], array_keys($model->sheets[0]->cells));
    }

    /** Our own model has no tables, and a formula that calls one would be damaged in a file written from it. */
    public function testAFormulaThatCallsATableNamesItsCells(): void
    {
        $cell = $this->read([])->sheets[1]->getCell('D2');

        self::assertSame(['=SUM($B$2:$B$3)', 30], [$cell?->formula, $cell?->value]);
    }

    /** @param array<string, string> $parts */
    private function read(array $parts): SpreadsheetModel
    {
        $dir = sys_get_temp_dir().'/importer-'.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            return (new SpreadsheetImporter())->import(WorkbookFixture::create($dir, $parts))['model'];
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    private static function stored(SpreadsheetModel $model): SpreadsheetModel
    {
        return SpreadsheetModel::fromArray(json_decode((string) json_encode($model->toArray()), true));
    }
}
