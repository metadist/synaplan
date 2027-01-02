<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run\Source;

use App\AI\Service\AiFacade;
use App\Service\File\PdfRasterizer;
use App\Service\Research\Run\Source\PdfVisionDocumentReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PdfVisionDocumentReaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pdf-vision-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    /** What a model says about a page without text is not a finding of the research. */
    public function testOnlyTheTextOfThePagesIsRead(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pdfToPng')->willReturn([$this->page('empty', false), $this->page('photo', true), $this->page('scan', true)]);
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('analyzeImage')->willReturnCallback(
            static fn (string $image): array => ['content' => 'scan.png' === $image ? 'Total: 120' : 'There is no visible text in the image.'],
        );

        $text = (new PdfVisionDocumentReader($rasterizer, $ai, new NullLogger(), $this->dir))->read('/stored/report.pdf', 'pdf', 1);

        self::assertSame('Total: 120', $text);
        self::assertSame([], glob($this->dir.'/*'), 'A picture of a page stayed behind.');
    }

    private function page(string $name, bool $hasMark): string
    {
        $picture = imagecreatetruecolor(40, 60);
        imagefill($picture, 0, 0, 0xFFFFFF);
        if ($hasMark) {
            imagesetpixel($picture, 20, 30, 0);
        }
        imagepng($picture, $this->dir.'/'.$name.'.png');

        return $this->dir.'/'.$name.'.png';
    }
}
