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

        self::assertSame([[4_651, 5_362]], $places->spans);
        self::assertStringContainsString('Notfallcode: 4711', mb_substr($text, 4_651, 5_362 - 4_651));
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
        yield 'words that stand apart' => ['contract and its number', 'contract number', false];
        yield 'nothing to look for' => ['some text', "  \n ", false];
    }

    public function testPlacesCloseTogetherAreOne(): void
    {
        $text = str_repeat('-', 1_000).'rent'.str_repeat('-', 100).'rent'.str_repeat('-', 1_000);

        self::assertSame([[650, 1_458]], TextPlaces::of($text, 'rent')->spans);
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

        $seen = 0;
        $offset = 0;
        for ($calls = 0; null !== $offset; ++$calls) {
            $places = TextPlaces::of($text, 'rent', $offset);
            $from = $offset;
            $offset = $places->next;
            $seen += mb_substr_count(mb_substr($text, $from, null === $offset ? null : $offset - $from), 'rent');
            self::assertLessThan(400, $calls, 'every call gets further');
        }
        self::assertSame(400, $seen);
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
