<?php

declare(strict_types=1);

namespace App\Tests\Unit\Plug\Extraction;

use App\Plug\Extraction\ExtractionSense;
use App\Plug\Extraction\SenseVerdict;
use App\Service\File\ReadingNote;
use PHPUnit\Framework\TestCase;

final class ExtractionSenseTest extends TestCase
{
    private const PAGE_OF_TEXT = 'The plan assumes 420 new customers in the first year and a gross margin of 31 percent.';

    /**
     * What the old deck reader returned for a 40-slide deck: long, varied,
     * and it says nothing.
     */
    public function testSlideHeadingsWithNothingUnderThemAreEmpty(): void
    {
        $text = implode("\n\n", array_map(static fn (int $n): string => '## Slide '.$n.' — Untitled', range(1, 40)));

        self::assertSame(SenseVerdict::EMPTY, (new ExtractionSense())->assess($text)->state);
    }

    public function testADeckWithTextOnMostSlidesMakesSense(): void
    {
        $slides = array_map(
            static fn (int $n): string => '## Slide '.$n.' — Chapter '.$n."\n\n".self::PAGE_OF_TEXT,
            range(1, 8),
        );
        $slides[] = '## Slide 9 — Agenda';
        $slides[] = "## Slide 10 — Untitled\n\n".ReadingNote::PICTURE_ONLY_SLIDE;

        $verdict = (new ExtractionSense())->assess(implode("\n\n", $slides));

        self::assertSame(SenseVerdict::OK, $verdict->state);
        self::assertSame(10, $verdict->units);
        self::assertSame(2, $verdict->unread);
    }

    public function testADeckOfPicturesWithAFewTitlesIsThin(): void
    {
        $slides = [];
        foreach (range(1, 10) as $n) {
            $slides[] = $n <= 3
                ? '## Slide '.$n.' — Chapter '.$n."\n\n".self::PAGE_OF_TEXT
                : '## Slide '.$n." — Untitled\n\n".ReadingNote::PICTURE_ONLY_SLIDE;
        }

        $verdict = (new ExtractionSense())->assess(implode("\n\n", $slides));

        self::assertSame(SenseVerdict::THIN, $verdict->state);
        self::assertSame(10, $verdict->units);
        self::assertSame(7, $verdict->unread);
    }

    /**
     * The reported PDF: forty pages of pictures with a footer each. The
     * footers alone passed the old length-and-entropy check.
     */
    public function testAFooterOnEveryPageIsNotTheDocument(): void
    {
        $pages = array_map(static fn (int $n): string => 'Confidential - ACME GmbH - '.$n, range(1, 40));

        $verdict = (new ExtractionSense())->assess(implode("\n\n", $pages), $pages);

        self::assertSame(SenseVerdict::THIN, $verdict->state);
        self::assertSame(40, $verdict->units);
        self::assertSame(40, $verdict->unread);
    }

    public function testADocumentWithACoverAndAFewEmptyPagesMakesSense(): void
    {
        $pages = ['Business plan 2027', self::PAGE_OF_TEXT, self::PAGE_OF_TEXT, '', self::PAGE_OF_TEXT, self::PAGE_OF_TEXT];

        self::assertSame(SenseVerdict::OK, (new ExtractionSense())->assess(implode("\n\n", $pages), $pages)->state);
    }

    public function testAShortNoteInASmallFileIsNotThin(): void
    {
        self::assertSame(SenseVerdict::OK, (new ExtractionSense())->assess('See you at 5.', null, 12_000)->state);
    }

    public function testNextToNoTextFromALargeFileIsThin(): void
    {
        $verdict = (new ExtractionSense())->assess('Scan 1', null, ExtractionSense::HEAVY_SOURCE_BYTES);

        self::assertSame(SenseVerdict::THIN, $verdict->state);
        self::assertNull($verdict->units);
    }

    public function testGlyphsWithoutACharacterMapAreUnreadable(): void
    {
        $replacement = str_repeat("\u{FFFD}\u{FFFD}\u{FFFD} \u{FFFD}\u{FFFD} ", 30);
        $privateUse = str_repeat("\u{F041}\u{F042}\u{F043} ", 30);
        $cidCodes = str_repeat('(cid:12)(cid:45)(cid:3) ', 30);

        foreach ([$replacement, $privateUse, $cidCodes] as $text) {
            self::assertSame(SenseVerdict::UNREADABLE, (new ExtractionSense())->assess('Page 1 '.$text)->state);
        }
    }

    public function testAFewBrokenGlyphsInRealTextStayReadable(): void
    {
        $text = str_repeat(self::PAGE_OF_TEXT.' ', 10)."Caf\u{FFFD} and na\u{FFFD}ve.";

        self::assertSame(SenseVerdict::OK, (new ExtractionSense())->assess($text)->state);
    }

    public function testTextInAnyScriptCounts(): void
    {
        $japanese = str_repeat('事業計画は初年度に四百二十の新規顧客を想定している。', 3);
        $arabic = str_repeat('تفترض الخطة أربعمائة وعشرين عميلا جديدا في السنة الأولى. ', 3);

        self::assertSame(SenseVerdict::OK, (new ExtractionSense())->assess($japanese)->state);
        self::assertSame(SenseVerdict::OK, (new ExtractionSense())->assess($arabic)->state);
    }

    public function testAReadingNoteIsNotContent(): void
    {
        $text = ReadingNote::partial(40, 30)."\n\n".'ab';

        self::assertSame(2, (new ExtractionSense())->assess($text)->substance);
    }

    public function testSubstanceCountsLettersAndDigitsAndKeepsRealSlideTitles(): void
    {
        self::assertSame(0, ExtractionSense::substance("## Slide 3 — Untitled\n\n## Page 4"));
        self::assertSame(6, ExtractionSense::substance('## Slide 3 — Agenda'));
        self::assertSame(5, ExtractionSense::substance('a1 b2 — c!'));
    }
}
