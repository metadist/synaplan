<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\TextPlaces;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Words in a long text are found with the text around them, counted in
 * characters, and never more of the text than one answer of a tool may hold.
 */
final class TextPlacesTest extends TestCase
{
    public function testAPlaceCarriesTheTextAroundItCountedInCharacters(): void
    {
        $text = str_repeat('ü', 5_000).' Notfallcode: 4711 '.str_repeat('ö', 5_000);

        $places = TextPlaces::of($text, 'notfallcode');

        self::assertSame([[5_001, 5_018]], $places->spans);
        self::assertSame('Notfallcode: 4711', mb_substr($text, 5_001, 17));
        self::assertNull($places->next);
    }

    #[DataProvider('spellings')]
    public function testWordsAreFoundHoweverTheTextBreaksThem(string $text, string $words, bool $found): void
    {
        self::assertSame($found, [] !== TextPlaces::of($text, $words)->spans);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function spellings(): iterable
    {
        yield 'a line break between two words' => ["the contract\n  number is 7", 'contract number', true];
        yield 'upper case and umlauts' => ['KÜNDIGUNG zum Ende', 'kündigung', true];
        yield 'signs of a pattern are plain text' => ['costs (net) 5.00 €', '(net) 5.00', true];
        yield 'a dot is no wildcard' => ['5x00', '5.00', false];
        yield 'an umlaut written as a letter and its dots' => ["Ku\u{308}ndigung zum Ende", 'Kündigung', true];
        yield 'a question that writes it so' => ['Kündigung zum Ende', "ku\u{308}ndigung", true];
        yield 'words that stand apart' => ['contract and its number', 'contract number', false];
        yield 'nothing to look for' => ['some text', "  \n ", false];
    }

    public function testPlacesCloseTogetherAreOne(): void
    {
        $text = str_repeat('-', 1_000).'rent'.str_repeat('-', 100).'rent'.str_repeat('-', 1_000);

        self::assertSame([[650, 1_458]], TextPlaces::of($text, 'rent')->spans);
    }

    /** "2,500.00" cut to "500.00" would be read as another amount. */
    public function testNoNumberIsCutAtTheEndsOfAPlace(): void
    {
        $text = str_repeat('12,500.00 ', 100).'rent '.str_repeat('98,765.43 ', 100);

        [[$from, $to]] = TextPlaces::of($text, 'rent')->spans;
        $words = explode(' ', trim(mb_substr($text, $from, $to - $from)));

        self::assertGreaterThan(60, \count($words));
        self::assertSame(['12,500.00', 'rent', '98,765.43'], array_values(array_unique($words)));
    }

    /** @param int $gap characters between two places: far apart, or so close that all are one */
    #[DataProvider('gaps')]
    public function testAWordThatIsEverywhereReturnsAPartAndWhereToGoOn(int $gap): void
    {
        $text = str_repeat('rent'.str_repeat('-', $gap), 400);

        $first = TextPlaces::of($text, 'rent');
        self::assertNotNull($first->next);
        self::assertLessThanOrEqual(TextPlaces::MAX_CHARS, self::chars($first));
        self::assertSame('rent', mb_substr($text, $first->next, 4));

        $shown = [];
        $offset = 0;
        for ($calls = 0; null !== $offset; ++$calls) {
            self::assertLessThan(400, $calls, 'every call gets further');
            $places = TextPlaces::of($text, 'rent', $offset);
            foreach ($places->spans as [$from, $to]) {
                foreach (range(0, 399) as $n) {
                    if ($n * (4 + $gap) >= $from && $n * (4 + $gap) + 4 <= $to) {
                        $shown[$n] = true;
                    }
                }
            }
            $offset = $places->next;
        }
        self::assertCount(400, $shown, 'no place is left out between two calls');
    }

    /** @return iterable<string, array{int}> */
    public static function gaps(): iterable
    {
        yield 'far apart' => [2_000];
        yield 'one after the other' => [20];
    }

    private static function chars(TextPlaces $places): int
    {
        return array_sum(array_map(static fn (array $span): int => $span[1] - $span[0], $places->spans));
    }
}
