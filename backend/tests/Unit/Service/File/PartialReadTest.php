<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\PartialRead;
use App\Service\File\ReadingNote;
use PHPUnit\Framework\TestCase;

final class PartialReadTest extends TestCase
{
    /** 62 letters and digits. */
    private const SLIDE_TEXT = 'Market size is EUR 36 million by 2028 with three competitors in the segment';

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

    /**
     * A deck that was converted to PDF on the way is still counted in
     * slides: that is what its owner calls them.
     */
    public function testAConvertedDeckStillCountsSlides(): void
    {
        [$text, $meta] = PartialRead::finish(
            ['Page one text', ['ext' => 'pdf', 'converted_from' => 'pptx', 'gate' => ['units' => 40, 'unread' => 30]]],
            [],
        );

        self::assertStringContainsString('only 10 of 40 slides', $text);
        self::assertSame('slide', $meta['coverage']['unit']);
    }

    /**
     * The search index is built from the Markdown form when there is one.
     * The note has to be there too, or search results hide what the chat says.
     */
    public function testTheMarkdownFormCarriesTheSameNote(): void
    {
        [$text, $meta] = PartialRead::finish(
            ['Slide text', ['ext' => 'pptx', 'markdown' => "## Slide 1 — Cover\n\nSlide text", 'gate' => ['units' => 12, 'unread' => 9]]],
            [],
        );

        $note = ReadingNote::partial(12, 9, ReadingNote::UNIT_SLIDE);
        self::assertSame($note."\n\nSlide text", $text);
        self::assertSame($note."\n\n## Slide 1 — Cover\n\nSlide text", $meta['markdown']);
    }

    public function testAMarkdownFormThatHasTheNoteIsLeftAlone(): void
    {
        $noted = ReadingNote::partial(4, 3)."\n\n# Report";

        [, $meta] = PartialRead::finish(['Report', ['markdown' => $noted, 'gate' => ['units' => 4, 'unread' => 3]]], []);

        self::assertSame($noted, $meta['markdown']);
    }

    /**
     * Tika reads a deck with text on 10 of 40 slides as one flat text. It
     * passes its gate, and it is the same partial read: it must not end the
     * chain as if the whole deck had been read.
     */
    public function testAFlatReadDoesNotOverruleAStepThatCountedTheSlides(): void
    {
        $counted = [self::SLIDE_TEXT, ['strategy' => 'structured_office', 'gate' => ['substance' => 62, 'units' => 40, 'unread' => 30]]];
        $flat = ['verdict' => 'not_applicable', 'passed' => true, 'pair' => [self::SLIDE_TEXT, ['strategy' => 'tika', 'gate' => ['passed' => true, 'reason' => 'not_applicable', 'substance' => 62]]]];

        $step = PartialRead::recheck($counted, $flat);

        self::assertFalse($step['passed']);
        self::assertSame('thin', $step['verdict']);
        self::assertArrayHasKey('pair', $step);
        [$text, $meta] = $step['pair'];
        self::assertSame(self::SLIDE_TEXT, $text);
        self::assertSame(
            ['passed' => false, 'reason' => 'thin', 'usable' => true, 'substance' => 62, 'units' => 40, 'unread' => 30],
            $meta['gate'],
        );
    }

    /**
     * A step that read the pictures brings far more text than the step
     * that found them empty. That one is a new read and stands.
     */
    public function testAReadThatSaysClearlyMoreStands(): void
    {
        $counted = [self::SLIDE_TEXT, ['gate' => ['substance' => 62, 'units' => 40, 'unread' => 30]]];
        $ocr = ['verdict' => 'not_applicable', 'passed' => true, 'pair' => [str_repeat(self::SLIDE_TEXT.' ', 4), ['strategy' => 'docling', 'gate' => ['passed' => true, 'reason' => 'not_applicable']]]];

        self::assertSame($ocr, PartialRead::recheck($counted, $ocr));
    }

    /**
     * A step that counted pages itself is taken at its word, whatever an
     * earlier step found: vision read every page of the converted deck.
     */
    public function testAStepWithItsOwnCountStands(): void
    {
        $counted = [self::SLIDE_TEXT, ['gate' => ['substance' => 62, 'units' => 40, 'unread' => 30]]];
        $vision = ['verdict' => 'quality_ok', 'passed' => true, 'pair' => [self::SLIDE_TEXT, ['strategy' => 'rasterize_vision', 'gate' => ['passed' => true, 'reason' => 'quality_ok', 'substance' => 62, 'units' => 40, 'unread' => 0]]]];

        self::assertSame($vision, PartialRead::recheck($counted, $vision));
    }

    public function testNothingIsRecheckedWithoutAKnownCount(): void
    {
        $flat = ['verdict' => 'not_applicable', 'passed' => true, 'pair' => [self::SLIDE_TEXT, ['strategy' => 'tika', 'gate' => ['passed' => true, 'reason' => 'not_applicable']]]];
        $uncounted = ['x', ['gate' => ['substance' => 1]]];
        $rejected = ['verdict' => 'empty', 'passed' => false];
        $converted = ['verdict' => 'converted', 'passed' => true, 'converted' => ['path' => '/tmp/a.pdf', 'ext' => 'pdf', 'mime' => 'application/pdf']];

        self::assertSame($flat, PartialRead::recheck(null, $flat));
        self::assertSame($flat, PartialRead::recheck($uncounted, $flat));
        self::assertSame($rejected, PartialRead::recheck([self::SLIDE_TEXT, ['gate' => ['substance' => 62, 'units' => 40, 'unread' => 30]]], $rejected));
        self::assertSame($converted, PartialRead::recheck([self::SLIDE_TEXT, ['gate' => ['substance' => 62, 'units' => 40, 'unread' => 30]]], $converted));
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
