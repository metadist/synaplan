<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Import;

use App\Service\Document\Import\SpreadsheetImporter;
use App\Service\Document\Model\SpreadsheetModel;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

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

        $stored = SpreadsheetModel::fromArray(json_decode((string) json_encode($model->toArray()), true));
        self::assertSame('Total 2026', $stored->sheets[0]->getCell('A1')->value);
        self::assertSame('=1+1', $stored->sheets[0]->getCell('A2')->formula);
        self::assertSame(2, $stored->sheets[0]->getCell('A2')->value);
    }
}
