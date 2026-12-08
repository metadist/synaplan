<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\AI\Service\AiFacade;
use App\Service\File\PdfPageReader;
use App\Service\File\PdfRasterizer;
use App\Service\File\PdfTextLayer;
use App\Service\File\TextCleaner;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * A real {@see PdfPageReader} around the collaborators a test controls.
 */
final class PdfPageReaderFactory
{
    /**
     * Without a text layer the reader cannot tell text pages from picture
     * pages, so it sends the rasterizer's first pages to vision. Tests that
     * drive the rasterizer and the vision model directly want exactly that.
     * The page count is unknown too, so nothing depends on the test file.
     */
    public static function withoutTextLayer(PdfRasterizer $rasterizer, AiFacade $aiFacade, string $uploadDir): PdfPageReader
    {
        return self::create($rasterizer, new PdfTextLayer(new NullLogger(), '/nonexistent/pdftotext', '/nonexistent/pdfinfo'), $aiFacade, $uploadDir);
    }

    public static function create(
        PdfRasterizer $rasterizer,
        PdfTextLayer $textLayer,
        AiFacade $aiFacade,
        string $uploadDir,
        ?MockClock $clock = null,
    ): PdfPageReader {
        return new PdfPageReader(
            $rasterizer,
            $textLayer,
            $aiFacade,
            new TextCleaner(),
            new NullLogger(),
            $clock ?? new MockClock(),
            $uploadDir,
        );
    }
}
