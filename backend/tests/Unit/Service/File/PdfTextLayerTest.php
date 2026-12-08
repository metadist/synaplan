<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\PdfTextLayer;
use App\Tests\Support\TestPdf;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PdfTextLayerTest extends TestCase
{
    private string $pdf;

    protected function setUp(): void
    {
        $this->pdf = sys_get_temp_dir().'/text-layer-'.bin2hex(random_bytes(4)).'.pdf';
    }

    protected function tearDown(): void
    {
        @unlink($this->pdf);
    }

    public function testEachPageComesBackAsItsOwnText(): void
    {
        $this->requirePdftotext();
        TestPdf::writeWithPages($this->pdf, ['First page text', '', "Third page\nsecond line"]);

        $pages = (new PdfTextLayer(new NullLogger()))->pages($this->pdf);

        self::assertNotNull($pages);
        self::assertCount(3, $pages);
        self::assertSame('First page text', $pages[0]);
        self::assertSame('', $pages[1]);
        self::assertStringContainsString('Third page', $pages[2]);
        self::assertStringContainsString('second line', $pages[2]);
    }

    public function testAPageWithoutTextAtTheEndStillCounts(): void
    {
        $this->requirePdftotext();
        TestPdf::writeWithPages($this->pdf, ['Only the first page has text', '', '']);

        $pages = (new PdfTextLayer(new NullLogger()))->pages($this->pdf);

        self::assertNotNull($pages);
        self::assertCount(3, $pages);
    }

    public function testAFileThatIsNotAPdfHasNoTextLayer(): void
    {
        $this->requirePdftotext();
        file_put_contents($this->pdf, 'PK not a pdf at all');

        self::assertNull((new PdfTextLayer(new NullLogger()))->pages($this->pdf));
    }

    public function testAMissingBinaryIsNotAnError(): void
    {
        TestPdf::writeWithPages($this->pdf, ['Some text']);

        self::assertNull((new PdfTextLayer(new NullLogger(), '/nonexistent/pdftotext'))->pages($this->pdf));
    }

    public function testAMissingFileHasNoTextLayer(): void
    {
        self::assertNull((new PdfTextLayer(new NullLogger()))->pages($this->pdf));
    }

    /**
     * The page count comes from `pdfinfo`, so it is still known when the
     * text of the file cannot be read.
     */
    public function testThePageCountIsKnownWithoutTheText(): void
    {
        if ('' === trim((string) shell_exec('command -v pdfinfo 2>/dev/null'))) {
            self::markTestSkipped('pdfinfo is required to count the pages of a PDF');
        }
        TestPdf::writeWithPages($this->pdf, ['One', '', 'Three', '']);

        self::assertSame(4, (new PdfTextLayer(new NullLogger(), '/nonexistent/pdftotext'))->pageCount($this->pdf));
    }

    public function testAnUnknownPageCountIsNotAnError(): void
    {
        TestPdf::writeWithPages($this->pdf, ['Some text']);
        $layer = new PdfTextLayer(new NullLogger(), 'pdftotext', '/nonexistent/pdfinfo');

        self::assertNull($layer->pageCount($this->pdf));
        self::assertNull($layer->pageCount($this->pdf.'.missing'));

        file_put_contents($this->pdf, 'PK not a pdf at all');
        self::assertNull((new PdfTextLayer(new NullLogger()))->pageCount($this->pdf));
    }

    private function requirePdftotext(): void
    {
        if ('' === trim((string) shell_exec('command -v pdftotext 2>/dev/null'))) {
            self::markTestSkipped('pdftotext is required to read a PDF text layer');
        }
    }
}
