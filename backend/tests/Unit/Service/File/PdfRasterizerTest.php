<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\PdfRasterizer;
use App\Tests\Support\TestPdf;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

/**
 * Issue #1794 — do not attempt Imagick when the PDF coder is blocked.
 */
final class PdfRasterizerTest extends TestCase
{
    protected function tearDown(): void
    {
        PdfRasterizer::resetImagickPdfProbeForTests();
    }

    public function testOverrideFalseDoesNotAttemptImagick(): void
    {
        $rasterizer = $this->rasterizer(imagickPdfAllowed: false);

        self::assertFalse($rasterizer->willAttemptImagick());
    }

    public function testOverrideTrueAttemptsImagickWhenExtensionExists(): void
    {
        $rasterizer = $this->rasterizer(imagickPdfAllowed: true);

        self::assertTrue($rasterizer->willAttemptImagick());
    }

    public function testBlockedImagickPathDoesNotLogImagickFailedWarning(): void
    {
        $dir = sys_get_temp_dir().'/rasterizer-'.bin2hex(random_bytes(4));
        self::assertTrue(mkdir($dir, 0775, true) || is_dir($dir));
        $pdf = $dir.'/sample.pdf';
        copy($this->tinyPdf(), $pdf);

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            /**
             * @param string       $message
             * @param array<mixed> $context
             */
            public function log($level, $message, array $context = []): void
            {
                if ('warning' === $level) {
                    $this->warnings[] = (string) $message;
                }
            }
        };

        if (!$this->pdftoppmAvailable()) {
            self::markTestSkipped('pdftoppm is required to assert the blocked-Imagick fallback');
        }

        $rasterizer = new PdfRasterizer($logger, $dir, 72, 1, 5000, false);
        $images = $rasterizer->pdfToPng($pdf);

        self::assertNotSame([], $images);
        self::assertSame('pdftoppm', $rasterizer->getLastEngine());
        self::assertFileExists($images[0]);
        self::assertGreaterThan(0, (int) filesize($images[0]));
        foreach ($logger->warnings as $warning) {
            self::assertStringNotContainsString('Imagick failed', $warning);
        }

        foreach (glob($dir.'/*') ?: [] as $leftover) {
            @unlink($leftover);
        }
        @rmdir($dir);
    }

    public function testProbePdfIsStructurallyComplete(): void
    {
        $method = new \ReflectionMethod(PdfRasterizer::class, 'minimalValidPdf');
        $pdf = $method->invoke(null);
        self::assertIsString($pdf);
        self::assertStringContainsString("xref\n", $pdf);
        self::assertStringContainsString("startxref\n", $pdf);

        $marker = "startxref\n";
        $offsetStart = strpos($pdf, $marker);
        self::assertNotFalse($offsetStart);
        $xrefOffset = (int) substr($pdf, $offsetStart + strlen($marker));
        self::assertSame('xref', substr($pdf, $xrefOffset, 4));
    }

    public function testProbeIsCachedAcrossInstances(): void
    {
        PdfRasterizer::resetImagickPdfProbeForTests();
        self::assertSame(0, PdfRasterizer::imagickPdfProbeCallCountForTests());

        $first = $this->rasterizer();
        $allowed = $first->willAttemptImagick();
        self::assertSame(1, PdfRasterizer::imagickPdfProbeCallCountForTests());

        $second = $this->rasterizer();
        self::assertSame($allowed, $second->willAttemptImagick());
        self::assertSame(1, PdfRasterizer::imagickPdfProbeCallCountForTests());
    }

    /**
     * pdftoppm pads the page number to the width of the page count, so a
     * 12-page PDF writes `-01.png` … `-12.png`. Looking for `-1.png` found
     * page 10 alone and left the other files behind.
     */
    public function testEveryPageOfALongPdfComesBackInOrder(): void
    {
        if (!$this->pdftoppmAvailable()) {
            self::markTestSkipped('pdftoppm is required to rasterize a multi-page PDF');
        }

        $dir = $this->workDir();
        $pdf = $dir.'/long.pdf';
        TestPdf::writeWithPages($pdf, array_map(static fn (int $n): string => 'Page '.$n, range(1, 12)));

        $rasterizer = new PdfRasterizer(new NullLogger(), $dir, 20, 10, 20000, false);
        $images = $rasterizer->pdfToPng($pdf);

        try {
            self::assertCount(10, $images);
            self::assertSame(array_keys($images), range(0, 9));
            foreach ($images as $image) {
                self::assertFileExists($image);
            }
            // The cap is the number of pages asked for: nothing else was written.
            self::assertCount(10, glob($dir.'/*.png') ?: []);
        } finally {
            $this->removeDir($dir);
        }
    }

    public function testNamedPagesAreRasterizedAndKeyedByPageNumber(): void
    {
        if (!$this->pdftoppmAvailable()) {
            self::markTestSkipped('pdftoppm is required to rasterize a multi-page PDF');
        }

        $dir = $this->workDir();
        $pdf = $dir.'/long.pdf';
        TestPdf::writeWithPages($pdf, array_map(static fn (int $n): string => 'Page '.$n, range(1, 12)));

        $rasterizer = new PdfRasterizer(new NullLogger(), $dir, 20, 10, 20000, false);
        $images = $rasterizer->pagesToPng($pdf, [11, 2, 3, 2]);

        try {
            self::assertSame([2, 3, 11], array_keys($images));
            self::assertCount(3, glob($dir.'/*.png') ?: []);
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * Scattered pages are one rasterizer call each. They share one time
     * limit: once it is used up, the pages already written come back and
     * the rest are skipped, instead of every call getting the full limit.
     */
    public function testScatteredPagesShareOneTimeLimit(): void
    {
        if (!$this->pdftoppmAvailable()) {
            self::markTestSkipped('pdftoppm is required to rasterize a multi-page PDF');
        }

        $dir = $this->workDir();
        $pdf = $dir.'/long.pdf';
        TestPdf::writeWithPages($pdf, array_map(static fn (int $n): string => 'Page '.$n, range(1, 5)));

        // One millisecond for the whole request: the first page is always
        // tried, and by the time it is written the limit has passed.
        $rasterizer = new PdfRasterizer(new NullLogger(), $dir, 20, 10, 1, false);
        $images = $rasterizer->pagesToPng($pdf, [1, 3, 5]);

        try {
            self::assertSame([1], array_keys($images));
            self::assertTrue($rasterizer->lastRunWasCut());
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * A rendering that ran to its end is not cut, and the mark of an
     * earlier cut run does not stay on the next one.
     */
    public function testARenderingThatFinishedIsNotCut(): void
    {
        if (!$this->pdftoppmAvailable()) {
            self::markTestSkipped('pdftoppm is required to rasterize a multi-page PDF');
        }

        $dir = $this->workDir();
        $pdf = $dir.'/short.pdf';
        TestPdf::writeWithPages($pdf, ['Page 1', 'Page 2', 'Page 3']);

        try {
            $hurried = new PdfRasterizer(new NullLogger(), $dir, 20, 10, 1, false);
            $hurried->pagesToPng($pdf, [1, 3]);
            self::assertTrue($hurried->lastRunWasCut());

            $rasterizer = new PdfRasterizer(new NullLogger(), $dir, 20, 10, 20000, false);
            self::assertCount(3, $rasterizer->pdfToPng($pdf));
            self::assertFalse($rasterizer->lastRunWasCut());
            self::assertSame([1, 3], array_keys($rasterizer->pagesToPng($pdf, [1, 3])));
            self::assertFalse($rasterizer->lastRunWasCut());
        } finally {
            $this->removeDir($dir);
        }
    }

    public function testTwoReadsOfOnePdfDoNotShareFiles(): void
    {
        if (!$this->pdftoppmAvailable()) {
            self::markTestSkipped('pdftoppm is required to rasterize a PDF');
        }

        $dir = $this->workDir();
        $pdf = $dir.'/twice.pdf';
        TestPdf::writeWithPages($pdf, ['Only page']);

        $rasterizer = new PdfRasterizer(new NullLogger(), $dir, 20, 10, 20000, false);
        $first = $rasterizer->pdfToPng($pdf);
        $second = $rasterizer->pdfToPng($pdf);

        try {
            self::assertCount(1, $first);
            self::assertCount(1, $second);
            self::assertNotSame($first[0], $second[0]);
        } finally {
            $this->removeDir($dir);
        }
    }

    private function workDir(): string
    {
        $dir = sys_get_temp_dir().'/rasterizer-'.bin2hex(random_bytes(4));
        self::assertTrue(mkdir($dir, 0775, true) || is_dir($dir));

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $leftover) {
            @unlink($leftover);
        }
        @rmdir($dir);
    }

    private function rasterizer(?bool $imagickPdfAllowed = null): PdfRasterizer
    {
        return new PdfRasterizer(
            new NullLogger(),
            sys_get_temp_dir(),
            72,
            1,
            5000,
            $imagickPdfAllowed,
        );
    }

    private function tinyPdf(): string
    {
        $path = dirname(__DIR__, 3).'/Fixtures/extraction/files/tiny.pdf';
        self::assertFileExists($path);

        return $path;
    }

    private function pdftoppmAvailable(): bool
    {
        $path = trim((string) shell_exec('command -v pdftoppm 2>/dev/null'));

        return '' !== $path;
    }
}
