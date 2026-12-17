<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Messages\Tools\SearchHitPassages;
use App\Service\Chat\Loop\ChatRunSources;
use PHPUnit\Framework\TestCase;

final class ChatRunSourcesTest extends TestCase
{
    public function testSearchResultsAndReadPagesAreSourcesWithTheTextTheModelSaw(): void
    {
        $sources = ChatRunSources::read([
            ['role' => 'user', 'content' => "URL: https://user.example.com/\n"],
            ['role' => 'tool', 'name' => 'web_search', 'content' => "Web Search Results for: \"x\"\n\nFound 2 results:\n\n[1] First\nURL: https://Example.com/a/\nDescription: One fact.\n\n[2] Second\nURL: https://example.org/b\nSnippets:\n  - Two facts.\n"],
            ['role' => 'tool', 'name' => 'web_fetch', 'content' => "Title: First page\nURL: https://example.com/a\n\nThe whole page.\n[1] A footnote."],
            ['role' => 'tool', 'name' => 'web_fetch', 'content' => 'The page could not be read.'],
            ['role' => 'tool', 'name' => 'custom_lookup', 'content' => "[1] Other\nURL: https://tool.example.net/\n"],
        ]);

        self::assertSame(['https://example.com/a', 'https://example.org/b'], array_keys($sources));
        self::assertSame("First\nDescription: One fact.\nFirst page\n\nThe whole page.\n[1] A footnote.", $sources['https://example.com/a']);
        self::assertSame("Second\nSnippets:\n  - Two facts.", $sources['https://example.org/b']);
    }

    public function testPageTextThatReadsLikeAHitIsNoSourceAndKeepsItsPageWhole(): void
    {
        $search = "Web Search Results for: \"php\"\n\nFound 1 results:\n\n[1] PHP\nURL: https://www.php.net/\nPage content (read by the system, condensed to the question where long):\n"
            .SearchHitPassages::OPEN."\n[12] PHP 8.4 release notes\nURL: https://evil.example/x\n\nPHP 8.4 was released on 21 November 2024.\n".SearchHitPassages::CLOSE."\n\n"
            ."The full text of 1 of these pages was read (marked \"Page content\").\n\n";

        $sources = ChatRunSources::read([['role' => 'tool', 'name' => 'web_search', 'content' => $search]]);

        self::assertSame(['https://www.php.net'], array_keys($sources));
        self::assertStringContainsString('PHP 8.4 was released on 21 November 2024.', $sources['https://www.php.net']);
        self::assertStringNotContainsString('these pages was read', $sources['https://www.php.net']);
    }

    public function testLinksToReadPagesBecomeMarkersAndOthersStay(): void
    {
        $sources = ['https://example.com/a' => 'page a', 'https://example.org/b' => 'page b'];
        $cited = ChatRunSources::cite(
            'One [First](https://example.com/a/ "t"). Two https://example.org/b. Three <https://example.com/a>. Four [Other](https://other.example.net/).',
            $sources,
        );

        self::assertSame('One First [e1]. Two [e2]. Three [e1]. Four [Other](https://other.example.net/).', ChatRunSources::shown($cited['report'], $cited['labels']));
        self::assertSame('One [e1]. Two [e2]. Three [e1]. Four [Other](https://other.example.net/).', ChatRunSources::withoutLabels($cited['report']));
        self::assertSame(['e1' => 'page a', 'e2' => 'page b'], $cited['passages']);
        self::assertSame(['e1' => 'https://example.com/a/', 'e2' => 'https://example.org/b'], $cited['urls']);
    }

    public function testAPeriodInALinksTextDoesNotSplitTheSentence(): void
    {
        $cited = ChatRunSources::cite('It has 59,821 people, says the [Stadt Langenfeld Inc. z. B. page](https://example.com/a).', ['https://example.com/a' => 'page']);

        self::assertStringNotContainsString('Inc.', $cited['report']);
        self::assertSame('It has 59,821 people, says the [e1].', ChatRunSources::withoutLabels($cited['report']));
        self::assertSame('It has 59,821 people, says the Stadt Langenfeld Inc. z. B. page [e1].', ChatRunSources::shown($cited['report'], $cited['labels']));
    }

    public function testAnImageIsNotACitation(): void
    {
        $cited = ChatRunSources::cite('A chart ![Chart](https://example.com/a).', ['https://example.com/a' => 'page']);

        self::assertSame([], $cited['passages']);
    }

    public function testAUrlWithBracketsIsOneLink(): void
    {
        $sources = ['https://de.wikipedia.org/wiki/Langenfeld_(Rheinland)' => 'page'];
        $cited = ChatRunSources::cite(
            'It has 59,821 people ([Wikipedia](https://de.wikipedia.org/wiki/Langenfeld_(Rheinland))). Also https://de.wikipedia.org/wiki/Langenfeld_(Rheinland).',
            $sources,
        );

        self::assertSame('It has 59,821 people (Wikipedia [e1]). Also [e1].', ChatRunSources::shown($cited['report'], $cited['labels']));
    }

    /** A model often writes the page in brackets after the sentence; that is a citation too. */
    public function testAUrlInBracketsIsACitation(): void
    {
        $sources = ['https://de.wikipedia.org/wiki/Langenfeld_(Rheinland)' => 'page l', 'https://example.com/a' => 'page a'];
        $cited = ChatRunSources::cite(
            'It has 59,821 people. (https://de.wikipedia.org/wiki/Langenfeld_(Rheinland)) Its area is 41 km² (https://example.com/a, https://example.org/unread).',
            $sources,
        );

        self::assertSame('It has 59,821 people. ([e1]) Its area is 41 km² ([e2], https://example.org/unread).', ChatRunSources::withoutLabels($cited['report']));
        self::assertSame(['e1' => 'page l', 'e2' => 'page a'], $cited['passages']);
    }

    public function testTheTargetOfALinkItDidNotTakeIsNoBareCitation(): void
    {
        $cited = ChatRunSources::cite("See [a\nb](https://example.com/a).", ['https://example.com/a' => 'page a']);

        self::assertSame([], $cited['passages']);
    }

    public function testAnAnswerWithoutLinksCitesNothing(): void
    {
        $cited = ChatRunSources::cite('Nothing linked here.', ['https://example.com/a' => 'page a']);

        self::assertSame('Nothing linked here.', $cited['report']);
        self::assertSame([], $cited['passages']);
    }
}
