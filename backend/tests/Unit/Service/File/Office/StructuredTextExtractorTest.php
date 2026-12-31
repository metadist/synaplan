<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File\Office;

use App\Service\File\Office\FormulaProcess;
use App\Service\File\Office\StructuredTextExtractor;
use App\Service\File\ReadingNote;
use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\Shape\Drawing\Gd;
use PhpOffice\PhpPresentation\Style\Color;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class StructuredTextExtractorTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/structured-'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    public function testSpreadsheetIsSheetBySheetWithA1CoordinatesAndFormulas(): void
    {
        $spreadsheet = new Spreadsheet();
        $first = $spreadsheet->getActiveSheet();
        $first->setTitle('Sales');
        $first->setCellValue('A1', 'Item');
        $first->setCellValue('B1', 'Qty');
        $first->setCellValue('A2', 'Widget');
        $first->setCellValue('B2', 2);
        $first->setCellValue('B3', '=SUM(B2:B2)');
        $second = $spreadsheet->createSheet();
        $second->setTitle('Notes');
        $second->setCellValue('A1', 'Hello');

        $path = $this->tmpDir.'/book.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        $markdown = $this->extractor(500)->extract($path, 'xlsx');

        $this->assertNotNull($markdown);
        $this->assertStringContainsString('## Sales', $markdown);
        $this->assertStringContainsString('| A | B |', $markdown);
        $this->assertStringContainsString('| 1 | Item | Qty |', $markdown);
        $this->assertStringContainsString('## Notes', $markdown);
        $this->assertStringContainsString('=SUM(B2:B2)', $markdown);
    }

    /** Some programs store no result for a formula, others store 0 for every formula. The reader sees no difference. */
    public function testAFormulaReadsTheSameWhateverResultTheFileHolds(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([['Item', 'Price', 'With tax'], ['=UPPER("a")', 10, '=ROUND(B2*1.19,2)'], ['b', 0, '=B2/B3']], strictNullComparison: true);
        for ($row = 4; $row <= 30; ++$row) {
            $sheet->setCellValue('B'.$row, '=B2+'.$row);
        }

        $path = $this->tmpDir.'/book.xlsx';
        $texts = [];
        foreach ([true, false] as $withResults) {
            (new Xlsx($spreadsheet))->setPreCalculateFormulas($withResults)->save($path);
            $texts[] = $this->extractor(500)->extract($path, 'xlsx');
        }
        $zip = new \ZipArchive();
        $zip->open($path);
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('</f>', '</f><v>0</v>', (string) $zip->getFromName('xl/worksheets/sheet1.xml')));
        $zip->close();
        $texts[] = $this->extractor(500)->extract($path, 'xlsx');

        self::assertSame($texts[0], $texts[1]);
        self::assertSame($texts[0], $texts[2]);
        self::assertStringContainsString('| 2 | =UPPER("a") → A | 10 | =ROUND(B2*1.19,2) → 11.9 |', (string) $texts[1]);
        self::assertStringContainsString('=B2/B3 → #DIV/0!', (string) $texts[1]);
        self::assertStringContainsString('B "Price": 29 values · numeric · min 0 · max 40', (string) $texts[1]);
    }

    /** Calculating creates the empty cells that a formula looks at. */
    public function testAnEmptyCellThatAFormulaLooksAtAddsNoColumn(): void
    {
        file_put_contents($this->tmpDir.'/book.csv', "a\n\"=IF(D9=\"\"\"\",7,8)\"\n");

        $markdown = (string) $this->extractor(500)->extract($this->tmpDir.'/book.csv', 'csv');

        self::assertStringContainsString("|   | A |\n", $markdown);
        self::assertStringEndsWith('=IF(D9="",7,8) → 7 |', $markdown);
    }

    public function testAFormulaInACsvFileIsCalculated(): void
    {
        file_put_contents($this->tmpDir.'/book.csv', "a,b\n2,=A2*21\n");

        self::assertStringContainsString('=A2*21 → 42', (string) $this->extractor(500)->extract($this->tmpDir.'/book.csv', 'csv'));
    }

    public function testAFileWhoseFormulaNeedsTooMuchMemoryIsReadWithoutCalculating(): void
    {
        file_put_contents($this->tmpDir.'/book.csv', "a,b\n2,=A2*21\n3,\"=SUM(SEQUENCE(1048576,200))\"\n");

        $markdown = (string) $this->extractor(500)->extract($this->tmpDir.'/book.csv', 'csv');

        self::assertStringContainsString('| 3 | 3 | =SUM(SEQUENCE(1048576,200)) |', $markdown);
        self::assertStringStartsWith(ReadingNote::formulasNotCalculated(), $markdown);
        self::assertTrue(ReadingNote::isUncalculated($markdown));
    }

    public function testAFileThatIsNoWorkbookHasNoText(): void
    {
        file_put_contents($this->tmpDir.'/book.xlsx', 'no workbook');

        self::assertNull($this->extractor(500)->extract($this->tmpDir.'/book.xlsx', 'xlsx'));
    }

    public function testCapsRowsAndNotesTheRemainder(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Big');
        $sheet->setCellValue('A1', 'N');
        for ($i = 2; $i <= 6; ++$i) {
            $sheet->setCellValue('A'.$i, $i);
        }
        $path = $this->tmpDir.'/big.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        $markdown = $this->extractor(3)->extract($path, 'xlsx');

        $this->assertNotNull($markdown);
        $this->assertStringContainsString('| 3 |', $markdown);
        $this->assertStringNotContainsString('| 6 |', $markdown);
        $this->assertStringContainsString('3 more rows', $markdown);
    }

    public function testLargeSheetGetsAnAllRowProfileAboveTheCappedTable(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Sales');
        $sheet->setCellValue('A1', 'Region');
        $sheet->setCellValue('B1', 'Revenue');
        $sheet->setCellValue('C1', 'Note');
        $regions = ['North', 'South', 'West'];
        for ($i = 2; $i <= 121; ++$i) {
            $sheet->setCellValue('A'.$i, $regions[$i % 3]);
            $sheet->setCellValue('B'.$i, ($i - 1) * 10); // 10 … 1200, sum = 72 600
        }
        $sheet->setCellValue('C2', 'only one note');
        $path = $this->tmpDir.'/sales.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        $markdown = $this->extractor(10)->extract($path, 'xlsx');

        $this->assertNotNull($markdown);
        $this->assertStringContainsString("## Sales\n\n### Profile\n", $markdown);
        $this->assertStringContainsString('- Rows: 121 (row 1 = header) · Columns: 3 (A–C)', $markdown);
        $this->assertStringContainsString('- Rows listed in the table below: 10 of 121', $markdown);
        $this->assertStringContainsString('A "Region": 120 values · 3 distinct text values · top: North (40), South (40), West (40)', $markdown);
        $this->assertStringContainsString('B "Revenue": 120 values · numeric · min 10 · max 1,200 · sum 72,600 · mean 605', $markdown);
        $this->assertStringContainsString('C "Note": 1 values · 1 distinct text value · value: only one note', $markdown);
        // The capped table still follows the profile.
        $this->assertStringContainsString('| 1 | Region | Revenue | Note |', $markdown);
        $this->assertStringContainsString('111 more rows', $markdown);
        $this->assertLessThan(strpos($markdown, '| 1 | Region'), strpos($markdown, '### Profile'));
    }

    public function testSmallSheetHasNoProfileBlock(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'x');
        $sheet->setCellValue('A2', 1);
        $path = $this->tmpDir.'/small.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        $markdown = $this->extractor(500)->extract($path, 'xlsx');

        $this->assertNotNull($markdown);
        $this->assertStringNotContainsString('### Profile', $markdown);
    }

    public function testDeckKeepsSlideTitlesAndNotes(): void
    {
        $presentation = new PhpPresentation();
        $slide = $presentation->getActiveSlide();
        $shape = $slide->createRichTextShape();
        $shape->createTextRun('Cover');
        $body = $slide->createRichTextShape();
        $body->createTextRun('Welcome');
        $noteShape = $slide->getNote()->createRichTextShape();
        $noteShape->createTextRun('Say hello');
        $color = new Color(Color::COLOR_BLACK);
        $noteShape->getActiveParagraph()->getFont()->setColor($color);

        $second = $presentation->createSlide();
        $title = $second->createRichTextShape();
        $title->createTextRun('Agenda');
        $second->createRichTextShape()->createTextRun('Item one');

        $path = $this->tmpDir.'/deck.pptx';
        \PhpOffice\PhpPresentation\IOFactory::createWriter($presentation, 'PowerPoint2007')->save($path);

        $markdown = $this->extractor(500)->extract($path, 'pptx');

        $this->assertNotNull($markdown);
        $this->assertStringContainsString('## Slide 1 — Cover', $markdown);
        $this->assertStringContainsString('Welcome', $markdown);
        $this->assertStringContainsString('_Notes:_ Say hello', $markdown);
        $this->assertStringContainsString('## Slide 2 — Agenda', $markdown);
    }

    /**
     * A slide that is one picture has no text to give. The extract says so,
     * so a reader does not take the bare heading for an empty slide.
     */
    public function testAPictureOnlySlideIsNamedAsOne(): void
    {
        $presentation = new PhpPresentation();
        $presentation->getActiveSlide()->createRichTextShape()->createTextRun('Cover');

        $picture = new Gd();
        $picture->setName('screenshot')
            ->setImageResource(imagecreatetruecolor(8, 8))
            ->setRenderingFunction(Gd::RENDERING_PNG)
            ->setMimeType(Gd::MIMETYPE_DEFAULT);
        $presentation->createSlide()->addShape($picture);

        $path = $this->tmpDir.'/pictures.pptx';
        \PhpOffice\PhpPresentation\IOFactory::createWriter($presentation, 'PowerPoint2007')->save($path);

        $markdown = $this->extractor(500)->extract($path, 'pptx');

        $this->assertNotNull($markdown);
        $this->assertStringContainsString('## Slide 1 — Cover', $markdown);
        $this->assertStringNotContainsString("## Slide 1 — Cover\n\n".ReadingNote::PICTURE_ONLY_SLIDE, $markdown);
        $this->assertStringContainsString("## Slide 2 — Untitled\n\n".ReadingNote::PICTURE_ONLY_SLIDE, $markdown);
    }

    private function extractor(int $maxRows): StructuredTextExtractor
    {
        return new StructuredTextExtractor(new NullLogger(), new FormulaProcess(new NullLogger()), $maxRows);
    }
}
