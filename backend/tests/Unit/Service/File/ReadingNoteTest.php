<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\ReadingNote;
use PHPUnit\Framework\TestCase;

final class ReadingNoteTest extends TestCase
{
    public function testItSaysHowMuchWasReadAndWhatIsMissing(): void
    {
        self::assertSame(
            '[Reading note: only 10 of 40 pages of this document could be read. The other 30 are pictures or scans, and their content is missing from the text below.]',
            ReadingNote::partial(40, 30),
        );
        self::assertSame(
            '[Reading note: only 11 of 12 slides of this document could be read. The other one is a picture or a scan, and its content is missing from the text below.]',
            ReadingNote::partial(12, 1, ReadingNote::UNIT_SLIDE),
        );
    }

    public function testWithoutAPageCountItStillSaysTheReadIsPartial(): void
    {
        $note = ReadingNote::partial(null, null);

        self::assertStringStartsWith('[Reading note: only part of this document could be read', $note);
        self::assertTrue(ReadingNote::isPartial($note."\n\nSome text"));
    }

    /**
     * "Only 0 of 3 slides could be read" above a text is a contradiction.
     * When no page counts as read, the note stays general.
     */
    public function testWithNoPageReadTheNoteNamesNoCount(): void
    {
        self::assertSame(ReadingNote::partial(null, null), ReadingNote::partial(3, 3, ReadingNote::UNIT_SLIDE));
    }

    public function testATextWithoutANoteIsNotPartial(): void
    {
        self::assertFalse(ReadingNote::isPartial('Quarterly revenue rose by 12 percent.'));
    }

    public function testANoteLostWhenTheTextWasCondensedIsPutBack(): void
    {
        $note = ReadingNote::partial(40, 30);
        $original = $note."\n\nForty pages of text that were condensed.";

        self::assertSame($note."\n\nShort version.", ReadingNote::carriedOver($original, 'Short version.'));
        self::assertSame("[Condensed]\n\n".$note."\n\nKept.", ReadingNote::carriedOver($original, "[Condensed]\n\n".$note."\n\nKept."));
        self::assertSame('Short version.', ReadingNote::carriedOver('A complete document.', 'Short version.'));
    }

    public function testAFileWithUncalculatedFormulasWasReadAsAWhole(): void
    {
        $note = ReadingNote::formulasNotCalculated();
        $text = $note."\n\n## Sheet1";

        self::assertTrue(ReadingNote::isUncalculated($text));
        self::assertFalse(ReadingNote::isPartial($text));
        self::assertFalse(ReadingNote::isUncalculated(ReadingNote::partial(40, 30)."\n\nText"));
        self::assertSame($note."\n\nShort version.", ReadingNote::carriedOver($text, 'Short version.'));
        self::assertSame('## Sheet1', trim(ReadingNote::withoutNotes($text)));
    }

    public function testNotesCanBeTakenOutOfTheText(): void
    {
        $text = ReadingNote::partial(40, 30)."\n\n## Slide 2 — Untitled\n\n".ReadingNote::PICTURE_ONLY_SLIDE."\n\nReal line";

        self::assertSame("## Slide 2 — Untitled\n\n\n\nReal line", trim(ReadingNote::withoutNotes($text)));
    }
}
