<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\PartialRead;
use App\Service\File\ReadingNote;
use PHPUnit\Framework\TestCase;

final class PartialReadTest extends TestCase
{
    public function testTheReadThatSaysMoreIsKept(): void
    {
        $footers = ['footers', ['strategy' => 'tika', 'gate' => ['substance' => 700]]];
        $pages = ['ten pages', ['strategy' => 'rasterize_vision', 'gate' => ['substance' => 2400]]];

        self::assertSame($pages, PartialRead::better($footers, $pages));
        self::assertSame($pages, PartialRead::better($pages, $footers));
        self::assertSame($footers, PartialRead::better(null, $footers));
    }

    public function testAnEarlierReadWinsATie(): void
    {
        $first = ['first', ['gate' => ['substance' => 100]]];
        $second = ['second', ['gate' => ['substance' => 100]]];

        self::assertSame($first, PartialRead::better($first, $second));
    }

    public function testThePartialResultCarriesANoteAndItsCoverage(): void
    {
        $attempts = [['key' => 'tika', 'verdict' => 'thin', 'ms' => 12]];
        [$text, $meta] = PartialRead::finish(
            ['Page one text', ['strategy' => 'rasterize_vision', 'ext' => 'pdf', 'gate' => ['units' => 40, 'unread' => 30]]],
            $attempts,
        );

        self::assertSame(ReadingNote::partial(40, 30)."\n\nPage one text", $text);
        self::assertSame('partial', $meta['quality']);
        self::assertSame(['unit' => 'page', 'total' => 40, 'unread' => 30], $meta['coverage']);
        self::assertSame($attempts, $meta['attempts']);
        self::assertSame('rasterize_vision', $meta['strategy']);
    }

    public function testADeckCountsSlides(): void
    {
        [$text, $meta] = PartialRead::finish(
            ['## Slide 1 — Cover', ['ext' => 'pptx', 'gate' => ['units' => 12, 'unread' => 9]]],
            [],
        );

        self::assertStringContainsString('only 3 of 12 slides', $text);
        self::assertSame('slide', $meta['coverage']['unit']);
    }

    public function testTheNoteIsNotWrittenTwice(): void
    {
        $noted = ReadingNote::partial(4, 3)."\n\nText";

        [$text] = PartialRead::finish([$noted, ['gate' => ['units' => 4, 'unread' => 3]]], []);

        self::assertSame($noted, $text);
    }

    public function testAnUploadAnswerReportsAPartialRead(): void
    {
        [, $meta] = PartialRead::finish(['Text', ['ext' => 'pdf', 'gate' => ['units' => 40, 'unread' => 30]]], []);

        self::assertSame(
            ['extraction_quality' => 'partial', 'extraction_coverage' => ['unit' => 'page', 'total' => 40, 'unread' => 30]],
            PartialRead::report($meta),
        );
    }

    public function testAnUploadAnswerSaysNothingAboutACompleteRead(): void
    {
        self::assertSame([], PartialRead::report(['strategy' => 'tika']));
        self::assertSame([], PartialRead::report([]));
    }

    public function testTheChainBudgetIsFortyFiveSeconds(): void
    {
        $started = 1_000_000_000;

        self::assertFalse(PartialRead::overBudget($started, $started + 45 * 1_000_000_000));
        self::assertTrue(PartialRead::overBudget($started, $started + 45 * 1_000_000_000 + 1));
    }
}
