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
     * Ten short transcripts say more than forty footers. With the same page
     * count on both sides, fewer unread pages win over more characters.
     */
    public function testTheReadThatCoversMorePagesBeatsALongerOne(): void
    {
        $footers = ['footers', ['strategy' => 'tika', 'gate' => ['substance' => 880, 'units' => 40, 'unread' => 40]]];
        $transcripts = ['ten invoices', ['strategy' => 'rasterize_vision', 'gate' => ['substance' => 700, 'units' => 40, 'unread' => 30]]];

        self::assertSame($transcripts, PartialRead::better($footers, $transcripts));
        self::assertSame($transcripts, PartialRead::better($transcripts, $footers));
    }

    public function testReadsThatCountedDifferentThingsAreComparedByTheirText(): void
    {
        $slides = ['deck', ['gate' => ['substance' => 880, 'units' => 40, 'unread' => 30]]];
        $pages = ['pdf', ['gate' => ['substance' => 700, 'units' => 12, 'unread' => 2]]];

        self::assertSame($slides, PartialRead::better($slides, $pages));
    }

    /**
     * Tika reads a deck with text on 10 of 40 slides as one flat text. It
     * passes its gate, and it is the same partial read: it must not end the
     * chain as if the whole deck had been read.
     */
    public function testAFlatReadDoesNotOverruleAStepThatCountedTheSlides(): void
    {
        $flat = ['verdict' => 'not_applicable', 'passed' => true, 'pair' => [self::SLIDE_TEXT, ['strategy' => 'tika', 'gate' => ['passed' => true, 'reason' => 'not_applicable', 'substance' => 62]]]];

        $step = PartialRead::recheck(['units' => 40, 'unread' => 30, 'substance' => 62], $flat);

        $thin = ['passed' => false, 'reason' => 'thin', 'usable' => true, 'substance' => 62, 'units' => 40, 'unread' => 30];
        self::assertFalse($step['passed']);
        self::assertSame('thin', $step['verdict']);
        self::assertSame($thin, $step['gate'] ?? null);
        self::assertArrayHasKey('pair', $step);
        [$text, $meta] = $step['pair'];
        self::assertSame(self::SLIDE_TEXT, $text);
        self::assertSame($thin, $meta['gate']);
    }

    /**
     * A deck of pictures: the deck reader counted forty slides and found no
     * text. Tika returns the footer of every slide. Forty footers are one
     * line said forty times, and they fill no slide.
     */
    public function testAFooterOnEverySlideFillsNothing(): void
    {
        $footers = implode("\n", array_map(static fn (int $slide): string => 'Confidential - ACME GmbH - '.$slide, range(1, 40)));
        $flat = ['verdict' => 'not_applicable', 'passed' => true, 'pair' => [$footers, ['strategy' => 'tika', 'gate' => ['passed' => true, 'reason' => 'not_applicable']]]];

        $step = PartialRead::recheck(['units' => 40, 'unread' => 40, 'substance' => 0], $flat);

        self::assertFalse($step['passed']);
        self::assertSame('thin', $step['verdict']);
        self::assertSame(40, $step['gate']['units'] ?? null);
        self::assertSame(40, $step['gate']['unread'] ?? null);
    }

    /**
     * A step that read the pictures brings text for the slides that were
     * empty: enough new, different lines to fill them. That is a new read.
     */
    public function testAReadThatFillsTheUnreadSlidesStands(): void
    {
        $slides = implode("\n", array_map(
            static fn (int $slide): string => 'Chapter '.\chr(65 + $slide % 26).\chr(65 + intdiv($slide, 26)).': '.self::SLIDE_TEXT,
            range(0, 29),
        ));
        $ocr = ['verdict' => 'not_applicable', 'passed' => true, 'pair' => [$slides, ['strategy' => 'docling', 'gate' => ['passed' => true, 'reason' => 'not_applicable']]]];

        self::assertSame($ocr, PartialRead::recheck(['units' => 40, 'unread' => 30, 'substance' => 62], $ocr));
    }

    /**
     * A step that counted pages itself is taken at its word, whatever an
     * earlier step found: vision read every page of the converted deck.
     */
    public function testAStepWithItsOwnCountStands(): void
    {
        $vision = ['verdict' => 'quality_ok', 'passed' => true, 'pair' => [self::SLIDE_TEXT, ['strategy' => 'rasterize_vision', 'gate' => ['passed' => true, 'reason' => 'quality_ok', 'substance' => 62, 'units' => 40, 'unread' => 0]]]];

        self::assertSame($vision, PartialRead::recheck(['units' => 40, 'unread' => 30, 'substance' => 62], $vision));
    }

    public function testNothingIsRecheckedWithoutAKnownCount(): void
    {
        $counted = ['units' => 40, 'unread' => 30, 'substance' => 62];
        $flat = ['verdict' => 'not_applicable', 'passed' => true, 'pair' => [self::SLIDE_TEXT, ['strategy' => 'tika', 'gate' => ['passed' => true, 'reason' => 'not_applicable']]]];
        $rejected = ['verdict' => 'empty', 'passed' => false];
        $converted = ['verdict' => 'converted', 'passed' => true, 'converted' => ['path' => '/tmp/a.pdf', 'ext' => 'pdf', 'mime' => 'application/pdf']];

        self::assertSame($flat, PartialRead::recheck(null, $flat));
        self::assertSame($rejected, PartialRead::recheck($counted, $rejected));
        self::assertSame($converted, PartialRead::recheck($counted, $converted));
    }

    /**
     * The chain remembers the count of a step that was rejected, also when
     * the step had no usable text at all: forty empty slides are still forty.
     */
    public function testARejectedStepsCountIsRemembered(): void
    {
        $empty = ['verdict' => 'empty', 'passed' => false, 'gate' => ['passed' => false, 'reason' => 'empty', 'substance' => 0, 'units' => 40, 'unread' => 40]];
        $thin = ['verdict' => 'thin', 'passed' => false, 'gate' => ['passed' => false, 'reason' => 'thin', 'usable' => true, 'substance' => 700, 'units' => 40, 'unread' => 30]];

        $counted = PartialRead::counted(null, $empty);
        self::assertSame(['units' => 40, 'unread' => 40, 'substance' => 0], $counted);

        // The count that leaves fewer pages unread replaces it, and is kept after that.
        $counted = PartialRead::counted($counted, $thin);
        self::assertSame(['units' => 40, 'unread' => 30, 'substance' => 700], $counted);
        self::assertSame($counted, PartialRead::counted($counted, $empty));
    }

    public function testAStepThatPassedOrCountedNothingLeavesTheCountAlone(): void
    {
        $passed = ['verdict' => 'quality_ok', 'passed' => true, 'pair' => ['text', ['gate' => ['passed' => true, 'reason' => 'quality_ok', 'substance' => 62, 'units' => 3, 'unread' => 1]]]];
        $uncounted = ['verdict' => 'low_quality', 'passed' => false, 'gate' => ['passed' => false, 'reason' => 'low_quality']];
        $allRead = ['verdict' => 'thin', 'passed' => false, 'gate' => ['passed' => false, 'reason' => 'thin', 'substance' => 5, 'units' => 3, 'unread' => 0]];

        self::assertNull(PartialRead::counted(null, $passed));
        self::assertNull(PartialRead::counted(null, $uncounted));
        self::assertNull(PartialRead::counted(null, $allRead));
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

    /**
     * Only a read without a count of its own takes the chain's total, and
     * only with a number of pages read that fits into it.
     */
    public function testTheKnownTotalIsOnlyLentToAReadThatHasNone(): void
    {
        $counted = ['units' => 40, 'unread' => 40, 'substance' => 0];
        $thin = ['passed' => false, 'reason' => 'thin', 'usable' => true, 'substance' => 900, 'units' => null, 'unread' => null];

        $lent = PartialRead::withKnownTotal($counted, ['Ten pages', ['pages_read' => 10, 'gate' => $thin]]);
        self::assertSame(40, $lent[1]['gate']['units']);
        self::assertSame(30, $lent[1]['gate']['unread']);
        self::assertSame(900, $lent[1]['gate']['substance']);

        $own = ['units' => 12, 'unread' => 2] + $thin;
        self::assertSame($own, PartialRead::withKnownTotal($counted, ['Text', ['pages_read' => 10, 'gate' => $own]])[1]['gate']);
        self::assertSame($thin, PartialRead::withKnownTotal($counted, ['Text', ['gate' => $thin]])[1]['gate']);
        self::assertSame($thin, PartialRead::withKnownTotal($counted, ['Text', ['pages_read' => 55, 'gate' => $thin]])[1]['gate']);
        self::assertSame($thin, PartialRead::withKnownTotal(null, ['Text', ['pages_read' => 10, 'gate' => $thin]])[1]['gate']);
    }
}
