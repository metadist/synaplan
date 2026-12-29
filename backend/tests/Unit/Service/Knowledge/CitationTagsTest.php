<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Knowledge;

use App\Service\Knowledge\CitationTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CitationTagsTest extends TestCase
{
    #[DataProvider('quotedTexts')]
    public function testQuotedTextLosesItsCitations(string $text, string $expected): void
    {
        self::assertSame($expected, CitationTags::strip($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quotedTexts(): iterable
    {
        yield 'a memory citation with the blank before it' => ['Deine Lieblingsfarbe ist Teal. [Memory:1796649562357527]', 'Deine Lieblingsfarbe ist Teal.'];
        yield 'a citation before the full stop' => ['Du magst Teal [Memory:42].', 'Du magst Teal.'];
        yield 'a message citation' => ['Wie im Brief [Message:1234] steht', 'Wie im Brief steht'];
        yield 'both kinds, any case, blanks and cut-off dots' => ['a [memory : 7...] b [MESSAGE:8] c', 'a b c'];
        yield 'several in a row' => ['x [Memory:1] [Memory:2] y', 'x y'];
        yield 'a blank before the bracket closes' => ['Du magst Teal [Memory:42 ] und Tee [Message: 8... ].', 'Du magst Teal und Tee.'];
        yield 'other brackets stay' => ['see [1] and [Doc:widget] and [Memory:abc]', 'see [1] and [Doc:widget] and [Memory:abc]'];
        yield 'a line break before a citation stays' => ["first\n[Memory:5] second", "first\n second"];
        yield 'no citation' => ['nothing to see', 'nothing to see'];
    }

    public function testTheMemoryIdsOfATextAreListedOnce(): void
    {
        self::assertSame(
            ['42', '1796649562357527', '007'],
            CitationTags::memoryIds('a [Memory:42] b [memory: 1796649562357527...] c [Memory:42] d [Message:9] e [Memory:007]'),
        );
        self::assertSame([], CitationTags::memoryIds('a [Message:9] b [Memory:abc]'));
        // The chat shows a badge for these too, so they are citations here as well.
        self::assertSame(['42', '43'], CitationTags::memoryIds('a [Memory:42 ] b [memory : 43...  ]'));
    }

    public function testOnlyTheNamedMemoryCitationsAreTakenOut(): void
    {
        $text = 'Teal [Memory:42]. Berlin [Memory:43] and [Message:42].';

        self::assertSame('Teal. Berlin [Memory:43] and [Message:42].', CitationTags::withoutMemories($text, ['42']));
        self::assertSame($text, CitationTags::withoutMemories($text, []));
        self::assertSame($text, CitationTags::withoutMemories($text, ['4']));
        self::assertSame('Teal. Berlin [Memory:43 ].', CitationTags::withoutMemories('Teal [Memory:42 ]. Berlin [Memory:43 ].', ['42']));
    }

    /**
     * A model cuts a long id short. From ten digits on the start of an id
     * can mean that memory, as it does for the badge in the chat.
     */
    public function testCitedDigitsCanMeanAnIdOrTheStartOfALongOne(): void
    {
        $ids = ['1796649562357527', '42'];

        self::assertTrue(CitationTags::canMean('1796649562357527', $ids));
        self::assertTrue(CitationTags::canMean('42', $ids));
        self::assertTrue(CitationTags::canMean('0042', $ids));
        self::assertTrue(CitationTags::canMean('1796649562', $ids));
        self::assertFalse(CitationTags::canMean('179664956', $ids), 'nine digits are too few to be the start of an id');
        self::assertFalse(CitationTags::canMean('4', $ids));
        self::assertFalse(CitationTags::canMean('17966495623575270', $ids), 'longer than the id it starts like');
        self::assertFalse(CitationTags::canMean('1796649500', $ids));
        self::assertFalse(CitationTags::canMean('0', $ids));
        self::assertFalse(CitationTags::canMean('42', []));
    }
}
