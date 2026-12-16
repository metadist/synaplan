<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatLoopTools;
use App\Service\Chat\Loop\ChatRunCitedNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChatRunCitedNumbersTest extends TestCase
{
    private const PAGES = [
        1 => 'https://www.ksta.de/g20',
        2 => 'https://e3g.org/news/g20',
        3 => 'https://example.com/a (b)',
        4 => 'https://ksta.de/g20/live',
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function answers(): iterable
    {
        yield 'one source' => ['The summit ends on 15 December [1].', 'The summit ends on 15 December [ksta.de](https://www.ksta.de/g20).'];
        yield 'two in one mark' => ['Brazil said no [1, 2].', 'Brazil said no [ksta.de](https://www.ksta.de/g20) [e3g.org](https://e3g.org/news/g20).'];
        yield 'two marks' => ['Brazil said no [1][2].', 'Brazil said no [ksta.de](https://www.ksta.de/g20) [e3g.org](https://e3g.org/news/g20).'];
        yield 'the same page again with no word between' => ['Said [1][1].', 'Said [ksta.de](https://www.ksta.de/g20).'];
        yield 'two pages of one site with no word between' => ['Said [1][4] and [4].', 'Said [ksta.de](https://www.ksta.de/g20) and [ksta.de](https://ksta.de/g20/live).'];
        yield 'the same page after a word' => ['One [1] and two [1].', 'One [ksta.de](https://www.ksta.de/g20) and two [ksta.de](https://www.ksta.de/g20).'];
        yield 'an unknown number' => ['Made up [9].', 'Made up.'];
        yield 'an unknown and a known number' => ['Mixed [9, 2].', 'Mixed [e3g.org](https://e3g.org/news/g20).'];
        yield 'an index that names no page' => ['Use items[7] here.', 'Use items[7] here.'];
        yield 'a number right after a word' => ['It ends in 2026[1].', 'It ends in 2026 [ksta.de](https://www.ksta.de/g20).'];
        yield 'a number right after a full stop' => ['It ends.[2] Next.', 'It ends. [e3g.org](https://e3g.org/news/g20) Next.'];
        yield 'two marks with a space between' => ['Said [1] [2].', 'Said [ksta.de](https://www.ksta.de/g20) [e3g.org](https://e3g.org/news/g20).'];
        yield 'an address the model wrote itself' => ['- PHP: https://e3g.org/news/g20 [2]', '- PHP: https://e3g.org/news/g20'];
        yield 'a link the model wrote itself' => ['- [e3g](https://e3g.org/news/g20) [2]', '- [e3g](https://e3g.org/news/g20)'];
        yield 'a link of its own after the mark' => ['- [2] [e3g](https://e3g.org/news/g20) – Title', '- [e3g.org](https://e3g.org/news/g20) – Title'];
        yield 'an address of its own after the mark' => ['See [2] https://e3g.org/news/g20.', 'See [e3g.org](https://e3g.org/news/g20).'];
        yield 'an address in angle brackets after the mark' => ['See [2] <https://e3g.org/news/g20> now', 'See [e3g.org](https://e3g.org/news/g20) now'];
        yield 'a link to another page after the mark' => ['Said [2] [x](https://other.example/) too.', 'Said [e3g.org](https://e3g.org/news/g20) [x](https://other.example/) too.'];
        yield 'an encoded copy after the mark' => ['Odd [3] [x](https://example.com/a%20%28b%29).', 'Odd [example.com](https://example.com/a%20%28b%29).'];
        yield 'a longer address the model wrote' => ['See https://e3g.org/news/g20-more [2].', 'See https://e3g.org/news/g20-more [e3g.org](https://e3g.org/news/g20).'];
        yield 'an address on an earlier line' => ["See https://e3g.org/news/g20\nIt said no [2].", "See https://e3g.org/news/g20\nIt said no [e3g.org](https://e3g.org/news/g20)."];
        yield 'a stray backtick ends with its line' => ["It`s so [7].\nNext [2].", "It`s so [7].\nNext [e3g.org](https://e3g.org/news/g20)."];
        yield 'a Markdown link' => ['See [1](https://other.example/) now.', 'See [1](https://other.example/) now.'];
        yield 'inline code' => ['Run `x[1]` and `[2]`.', 'Run `x[1]` and `[2]`.'];
        yield 'a code block' => ["```\nlist = [1]\n```\nDone [2].", "```\nlist = [1]\n```\nDone [e3g.org](https://e3g.org/news/g20)."];
        yield 'a tool block' => ["Text [2].\n<use_tool>\n{\"a\": [1]}\n</use_tool>", "Text [e3g.org](https://e3g.org/news/g20).\n<use_tool>\n{\"a\": [1]}\n</use_tool>"];
        yield 'an address with brackets and a space' => ['Odd [3].', 'Odd [example.com](https://example.com/a%20%28b%29).'];
        yield 'brackets that are no source' => ['A [note] and [ 1 ].', 'A [note] and [ksta.de](https://www.ksta.de/g20).'];
        yield 'at the very end' => ['End [2]', 'End [e3g.org](https://e3g.org/news/g20)'];
    }

    #[DataProvider('answers')]
    public function testSourceNumbersBecomeLinks(string $answer, string $expected): void
    {
        self::assertSame($expected, ChatRunCitedNumbers::resolve($answer, self::PAGES));
    }

    #[DataProvider('answers')]
    public function testTheStreamShowsWhatTheStoredAnswerHolds(string $answer, string $expected): void
    {
        foreach ([1, 2, 3, 7] as $size) {
            $cited = new ChatRunCitedNumbers(self::PAGES);
            $shown = '';
            foreach (str_split($answer, $size) as $piece) {
                $shown .= $cited->text($piece);
            }
            $shown .= $cited->end();

            self::assertSame($expected, $shown, "in pieces of {$size}");
        }
    }

    public function testANumberIsHeldBackUntilItIsDecided(): void
    {
        $cited = new ChatRunCitedNumbers(self::PAGES);

        self::assertSame('Fact', $cited->text('Fact [1'));
        self::assertSame(' [ksta.de](https://www.ksta.de/g20), more', $cited->text('], more'));
    }

    public function testANumberThatIsNoSourceIsNotHeldLong(): void
    {
        $cited = new ChatRunCitedNumbers(self::PAGES);

        self::assertSame('Chapter [x] next', $cited->text('Chapter [x] next'));
    }

    public function testTheAnswerOfAFinishCallIsLinkedAndOtherCallsStay(): void
    {
        $calls = [
            ['id' => 'a', 'name' => 'web_search', 'args' => ['query' => 'G20 [1]']],
            ['id' => 'b', 'name' => ChatLoopTools::FINISH, 'args' => ['result' => 'Done [2].', 'outcome' => 'done']],
        ];

        $linked = ChatRunCitedNumbers::inFinish($calls, self::PAGES);

        self::assertSame($calls[0], $linked[0]);
        self::assertSame('Done [e3g.org](https://e3g.org/news/g20).', $linked[1]['args']['result']);
        self::assertSame('done', $linked[1]['args']['outcome']);
    }

    public function testAPageWhoseHostIsNoPlainNameGetsNoLink(): void
    {
        self::assertSame('Bad.', ChatRunCitedNumbers::resolve('Bad [1].', [1 => 'https://exa_mple.com/x']));
        self::assertSame('Bad.', ChatRunCitedNumbers::resolve('Bad [1].', [1 => 'ftp://example.com/x']));
    }
}
