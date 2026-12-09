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

    /**
     * Empty, and still a count: the chain needs to know that forty slides
     * exist when a later step returns a text without slide headings.
     */
    public function testEmptySlidesAreStillCounted(): void
    {
        $verdict = (new ExtractionSense())->assess(
            "## Slide 1 — Untitled\n\n".ReadingNote::PICTURE_ONLY_SLIDE."\n\n## Slide 2 — Untitled\n\n".ReadingNote::PICTURE_ONLY_SLIDE."\n\n## Slide 3 — Untitled",
        );

        self::assertSame(SenseVerdict::EMPTY, $verdict->state);
        self::assertSame(3, $verdict->units);
        self::assertSame(3, $verdict->unread);
        self::assertNull((new ExtractionSense())->assess('   ')->units);
    }

    /**
     * A footer that comes back on every page says nothing new, whatever
     * page number it carries. Lines that say different things all count.
     */
    public function testRepeatedLinesCountOnce(): void
    {
        $same = "Confidential - ACME GmbH\nconfidential  -  ACME GmbH\nConfidential - ACME GmbH";
        self::assertSame(ExtractionSense::substance('Confidential - ACME GmbH'), ExtractionSense::distinctSubstance($same, 3));

        $numbered = implode("\n", array_map(static fn (int $n): string => 'Confidential - ACME GmbH - Page '.$n.' of 40', range(1, 40)));
        self::assertSame(
            ExtractionSense::substance('Confidential - ACME GmbH - Page 1 of 40'),
            ExtractionSense::distinctSubstance($numbered, 40),
        );

        self::assertSame(ExtractionSense::substance("Revenue grew\nCosts fell"), ExtractionSense::distinctSubstance("Revenue grew\nCosts fell", 2));
    }

    /**
     * Rows of a table differ only in their figures, and each of them is
     * data: a year, an amount, a percentage or a decimal is no page counter.
     */
    public function testRowsThatDifferInTheirFiguresAllCount(): void
    {
        $rows = [];
        foreach (range(1, 40) as $n) {
            $rows[] = 'Revenue '.(2000 + $n).': '.($n * 1500);
            $rows[] = 'Margin: '.$n.' %';
            $rows[] = 'Churn '.$n.'.5';
            $rows[] = 'Invoice total € '.$n;
            $rows[] = 'Product '.$n.' EUR '.(1000 + $n);
            $rows[] = 'Share '.$n.'/100';
            $rows[] = 'Lot '.$n.' of 500';
        }
        $text = implode("\n", $rows);

        self::assertSame(ExtractionSense::substance($text), ExtractionSense::distinctSubstance($text, 40));
    }

    /**
     * `3 / 40` and `3 of 40` are page counters when 40 is the page count.
     */
    public function testACounterWithATotalNamesThePageCount(): void
    {
        foreach (['Page %d / 40', 'Page %d of 40', 'Seite %d von 40', 'ACME GmbH | %d/40'] as $footer) {
            $pages = implode("\n", array_map(static fn (int $n): string => sprintf($footer, $n), range(1, 40)));

            self::assertSame(ExtractionSense::substance(sprintf($footer, 1)), ExtractionSense::distinctSubstance($pages, 40), $footer);
        }
    }

    /**
     * A numbered line is a header or footer only when it comes back on at
     * least half of the pages, and only when its number can be a page of
     * this document.
     */
    public function testANumberedLineOnAFewPagesIsNotAFooter(): void
    {
        $chapters = "Chapter 1\nChapter 2\nChapter 3";
        self::assertSame(ExtractionSense::substance($chapters), ExtractionSense::distinctSubstance($chapters, 40));

        $beyond = implode("\n", array_map(static fn (int $n): string => 'Order '.$n, range(101, 140)));
        self::assertSame(ExtractionSense::substance($beyond), ExtractionSense::distinctSubstance($beyond, 40));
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
