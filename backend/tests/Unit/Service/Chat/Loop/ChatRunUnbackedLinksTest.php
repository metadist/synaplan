<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunSources;
use App\Service\Chat\Loop\ChatRunUnbackedLinks;
use App\Service\Research\Run\Stage\DraftSentences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChatRunUnbackedLinksTest extends TestCase
{
    private const SOURCES = [
        'https://example.com/a' => 'Page A',
        'https://example.org/b' => 'Page B',
    ];

    /** @return iterable<string, array{string, string}> */
    public static function answers(): iterable
    {
        yield 'a site name at the end goes' => [
            'The fix shipped in 4.2 [example.com](https://example.com/a).',
            'The fix shipped in 4.2.',
        ];
        yield 'words that carry the sentence stay' => [
            'The sync is 7 times faster, says [the blog](https://example.com/a).',
            'The sync is 7 times faster, says the blog.',
        ];
        yield 'a named site at the end goes too' => [
            'Hopfield built an associative memory [Kungl. Vetenskapsakademien](https://example.com/a).',
            'Hopfield built an associative memory.',
        ];
        yield 'words that carry a German sentence stay' => [
            'Die Sync ist 7-mal schneller, laut [dem Blog](https://example.com/a).',
            'Die Sync ist 7-mal schneller, laut dem Blog.',
        ];
        yield 'a link inside the sentence keeps its words' => [
            'The [release notes](https://example.com/a) list 12 options.',
            'The release notes list 12 options.',
        ];
        yield 'a list of links in brackets goes' => [
            'The fix shipped in 4.2 ([A](https://example.com/a), [B](https://example.org/b)).',
            'The fix shipped in 4.2.',
        ];
        yield 'a bare URL in brackets goes' => [
            'The fix shipped in 4.2. (https://example.com/a)',
            'The fix shipped in 4.2.',
        ];
        yield 'an autolink at the end goes' => [
            'The fix shipped in 4.2 <https://example.com/a>.',
            'The fix shipped in 4.2.',
        ];
    }

    #[DataProvider('answers')]
    public function testAnUnbackedStatementLosesItsLinkButNotItsWords(string $answer, string $expected): void
    {
        self::assertSame($expected, $this->strip($answer, 0));
    }

    public function testOtherSentencesKeepTheirLinks(): void
    {
        $answer = "## Result\n\nThe fix shipped in 4.2 [A](https://example.com/a). It has 12 options [B](https://example.org/b).\n\n- A link elsewhere: [docs](https://docs.example.net/x)";

        self::assertSame(
            "## Result\n\nThe fix shipped in 4.2 [A](https://example.com/a). It has 12 options.\n\n- A link elsewhere: [docs](https://docs.example.net/x)",
            $this->strip($answer, 1),
        );
    }

    public function testAMovedStatementNamesItsNewPagesBeforeItsFullStop(): void
    {
        $answer = 'The fix shipped in 4.2 [A](https://example.com/a). It has 12 options ([B](https://example.org/b)).';
        $cited = ChatRunSources::cite($answer, self::SOURCES);
        $sentence = ChatRunSources::withoutLabels(DraftSentences::split($cited['report'])[1]);

        self::assertSame(
            'The fix shipped in 4.2 [A](https://example.com/a). It has 12 options [example.com](https://example.com/a), [new.example.net](https://www.new.example.net/page?x=1).',
            ChatRunUnbackedLinks::strip($answer, $cited, [], [$sentence => ['https://example.com/a', 'https://www.new.example.net/page?x=1']]),
        );
    }

    /** A page's address comes from a tool result, so it is written in a way that cannot end the link early. */
    public function testAMovedLinkCannotBreakOutOfItsMarkdown(): void
    {
        $answer = 'It has 12 options ([B](https://example.org/b)).';
        $cited = ChatRunSources::cite($answer, self::SOURCES);
        $sentence = ChatRunSources::withoutLabels(DraftSentences::split($cited['report'])[0]);

        self::assertSame(
            'It has 12 options [wiki.example.net](https://wiki.example.net/PHP_%28language%29?a=%5B1%5D).',
            ChatRunUnbackedLinks::strip($answer, $cited, [], [$sentence => [
                'https://wiki.example.net/PHP_(language)?a=[1]',
                'javascript:alert(1)',
                'https://bad](https://evil.example/',
            ]]),
        );
    }

    public function testAnUnknownSentenceLeavesTheAnswerUntouched(): void
    {
        $answer = 'The fix shipped in 4.2 [A](https://example.com/a).';
        $cited = ChatRunSources::cite($answer, self::SOURCES);

        self::assertSame($answer, ChatRunUnbackedLinks::strip($answer, $cited, ['Something else [e1].', '']));
    }

    /** Strips the links of the statement at $index, named as the check names it: without link texts. */
    private function strip(string $answer, int $index): string
    {
        $cited = ChatRunSources::cite($answer, self::SOURCES);
        $sentences = array_values(array_filter(
            array_map(ChatRunSources::withoutLabels(...), DraftSentences::split($cited['report'])),
            static fn (string $s): bool => str_contains($s, '[e'),
        ));

        return ChatRunUnbackedLinks::strip($answer, $cited, [$sentences[$index]]);
    }
}
