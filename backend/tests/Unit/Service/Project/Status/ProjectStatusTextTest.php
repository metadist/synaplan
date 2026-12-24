<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Status;

use App\Service\Project\Status\ProjectStatusText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ProjectStatusTextTest extends TestCase
{
    private const NOTARY = '0b0f6f0e-6c1d-4a59-9d0f-3f1f5f0a7a11';
    private const TILES = '7a4de3f1-52b8-4d5c-8b1e-9d2a6c3f4e55';

    public function testANumberBecomesTheItemsUuidAndATimeBecomesAMomentInUtc(): void
    {
        $stored = $this->stored('The [[item:1|notary date]] is next, [[on:2026-11-30T10:00]]. The [[item:2|tiles]] wait [[since:2026-11-22]].');

        self::assertSame(
            'The [[item:'.self::NOTARY.'|notary date]] is next, [[on:2026-11-30T09:00:00Z]]. The [[item:'.self::TILES.'|tiles]] wait [[since:2026-11-22]].',
            $stored,
        );
    }

    public function testATimeIsReadInTheZoneTheModelWasGivenAcrossSummerTime(): void
    {
        self::assertSame('Next: [[on:2026-07-01T08:00:00Z]].', $this->stored('Next: [[on:2026-07-01T10:00]].'));
        self::assertSame('Next: [[on:2026-07-01]].', $this->stored('Next: [[on:2026-07-01]].'), 'a day stays a day');
    }

    public function testAnItemTheModelMadeUpIsShownAsItsPlainWords(): void
    {
        self::assertSame('The transfer is next.', $this->stored('The [[item:9|transfer]] is next.'));
        self::assertSame('The transfer is next.', $this->stored('The [[item:'.self::NOTARY.'|transfer]] is next.'), 'a uuid is not a number of the list');
        self::assertSame('The transfer is next.', $this->stored('The [[item:1 or 2|transfer]] is next.'));
    }

    public function testWordsOfALinkCannotWriteAMarkerOfTheirOwn(): void
    {
        self::assertSame('See [[item:'.self::NOTARY.'|a b]].', $this->stored('See [[item:1|a|b]].'));
    }

    public function testAStatusIsForeignOnlyWhenBothLanguagesAreKnownAndDiffer(): void
    {
        self::assertTrue(ProjectStatusText::isForeignTo('[[lang:en]]Next.', 'de'));
        self::assertFalse(ProjectStatusText::isForeignTo('[[lang:de]]Weiter.', 'de'));
        self::assertFalse(ProjectStatusText::isForeignTo('[[lang:en]]Next.', null));
        self::assertFalse(ProjectStatusText::isForeignTo('Next. [[lang:en]]', 'de'), 'a status from before the language was stored');
        self::assertFalse(ProjectStatusText::isForeignTo(null, 'de'));
    }

    public function testLineBreaksAndControlCharactersBecomeOneSpace(): void
    {
        self::assertSame('One. Two.', $this->stored("One.\n\n\tTwo.\u{0007}"));
    }

    #[DataProvider('unreadable')]
    public function testATextThatCannotBeReadLeavesNoStatus(string $written): void
    {
        self::assertNull($this->stored($written));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadable(): iterable
    {
        yield 'empty' => ['  '];
        yield 'too long' => [str_repeat('word ', 200)];
        yield 'a day that does not exist' => ['Next: [[on:2026-02-31]].'];
        yield 'a moment that does not exist' => ['Next: [[on:2026-02-31T10:00]].'];
        yield 'words instead of a day' => ['Waiting [[since:last week]].'];
        yield 'an unknown marker' => ['Open [[link:https://example.com]].'];
        yield 'a link without words' => ['See [[item:1|]].'];
        yield 'a marker that never ends' => ['The [[item:1|notary is next.'];
        yield 'a marker that never starts' => ['The notary]] is next.'];
        yield 'only a broken marker' => ['[[on:soon]]'];
    }

    private function stored(string $written): ?string
    {
        return ProjectStatusText::stored($written, [1 => self::NOTARY, 2 => self::TILES], new \DateTimeZone('Europe/Berlin'));
    }

    public function testADayCopiedFromALineBecomesItsMarker(): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');

        self::assertSame(
            'Overdue since [[on:2026-12-21]], the notary comes [[on:2026-12-28T09:00:00Z]], the painter [[on:2026-12-29T07:30:00Z]].',
            ProjectStatusText::stored('Overdue since Mon 2026-12-21, the notary comes 2026-12-28 10:00, the painter 2026-12-29 at 08:30.', [], $zone),
        );
        self::assertSame(
            'No day: 2026-13-45, order 12026-12-21-7.',
            ProjectStatusText::stored('No day: 2026-13-45, order 12026-12-21-7.', [], $zone),
        );
    }

    public function testTheKindOfALineInPlaceOfTheWordItemStillNamesTheItem(): void
    {
        self::assertSame(
            '[[item:u-1|Paying the deposit]] is late, the [[item:u-2|notary]] comes.',
            ProjectStatusText::stored('[[task:1|Paying the deposit]] is late, the [[date:2|notary]] comes.', [1 => 'u-1', 2 => 'u-2'], new \DateTimeZone('UTC')),
        );
        self::assertNull(ProjectStatusText::stored('[[link:1|Paying]] is late.', [1 => 'u-1'], new \DateTimeZone('UTC')));
    }

    public function testTheStoredTextIsLedByItsLanguage(): void
    {
        self::assertSame('[[lang:tr]]Sırada noter var.', ProjectStatusText::inLanguage('Sırada noter var.', 'tr'));
        self::assertSame('Next.', ProjectStatusText::inLanguage('Next.', 'x]]'), 'anything but a two-letter code leaves the text as it is');
    }

    public function testAnAnswerCannotBringALanguageOfItsOwn(): void
    {
        self::assertNull(ProjectStatusText::stored('[[lang:de]]Next.', [], new \DateTimeZone('UTC')));
    }

    /** The page's words for a day bring their "am" or "on" along; one of the model's would stand there twice. */
    #[TestWith(['de', 'Das Aufmaß ist am [[on:2026-12-29]].', 'Das Aufmaß ist [[on:2026-12-29]].'])]
    #[TestWith(['de', 'Holz holen bis [[on:2026-12-29]], Anruf um [[on:2026-12-29T14:00:00Z]].', 'Holz holen [[on:2026-12-29]], Anruf [[on:2026-12-29T14:00:00Z]].'])]
    #[TestWith(['de', 'Im Programm [[on:2026-12-29]].', 'Im Programm [[on:2026-12-29]].'])]
    #[TestWith(['en', 'The call is scheduled for on [[on:2027-01-08]].', 'The call is scheduled [[on:2027-01-08]].'])]
    #[TestWith(['fr', 'Le relevé aura lieu le [[on:2026-12-29]], à finir avant [[on:2027-01-08]].', 'Le relevé aura lieu [[on:2026-12-29]], à finir avant [[on:2027-01-08]].'])]
    #[TestWith(['es', 'Vence antes del [[on:2026-12-28]] o para [[on:2027-01-08]].', 'Vence [[on:2026-12-28]] o para [[on:2027-01-08]].'])]
    #[TestWith(['tr', 'Ölçüm [[on:2026-12-29]] yapılacak.', 'Ölçüm [[on:2026-12-29]] yapılacak.'])]
    public function testAWordBeforeADayDoesNotStandTwice(string $locale, string $written, string $expected): void
    {
        self::assertSame('[[lang:'.$locale.']]'.$expected, ProjectStatusText::inLanguage($written, $locale));
    }
}
