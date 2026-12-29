<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Search;

use App\Service\Project\Search\ProjectSearchRank;
use App\Service\Project\Search\ProjectSearchText;
use App\Service\Project\Search\ProjectSearchWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectSearchTextTest extends TestCase
{
    /** @param list<string> $words */
    #[DataProvider('queries')]
    public function testAQuestionLeavesTheWordsThatSaySomething(string $query, array $words): void
    {
        self::assertSame($words, ProjectSearchWords::of($query));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function queries(): iterable
    {
        yield 'German' => ['Wo haben wir über die Fliesen gesprochen?', ['fliesen']];
        yield 'a single digit tells two things apart' => ['Raum 6 a', ['raum', '6']];
        yield 'English' => ['Where did we talk about the tiles?', ['tiles']];
        yield 'only small words are searched as they are' => ['wir haben', ['wir', 'haben']];
        yield 'punctuation, doubles and single letters' => ['"Tiles", tiles - x 4.800', ['tiles', '4.800']];
        yield 'one letter alone' => ['x', ['x']];
        yield 'one character is a word in Chinese' => ['瓷 砖', ['瓷', '砖']];
        yield 'nothing to search for' => [' ?! … ', []];
        yield 'broken bytes' => ["tiles \xC3", ['tiles']];
    }

    public function testARareWordOutweighsACommonOne(): void
    {
        self::assertSame([1], ProjectSearchRank::best(['please call', 'please order tiles', 'please wait', 'please pay'], ['please', 'tiles']));
        self::assertSame([0, 2], ProjectSearchRank::best(['tiles', 'grout', 'more tiles'], ['tiles']), 'equal ones keep their order');
        self::assertSame([1], ProjectSearchRank::best(['order 12', 'order 4711'], ['4711']), 'a number is a word');
        self::assertSame([], ProjectSearchRank::best(['grout'], ['tiles']));
    }

    public function testThePassageIsCutAroundTheWordAndMarksIt(): void
    {
        $parts = ProjectSearchText::passage(str_repeat('before ', 30)."the Müller\n offer".str_repeat(' after', 60), ['muller'], 60, 20);

        self::assertSame(['…', '…'], [$parts[0]['text'], $parts[\count($parts) - 1]['text']]);
        self::assertSame(['Müller'], array_column(array_filter($parts, static fn (array $part): bool => $part['match']), 'text'));
        self::assertStringContainsString('the Müller offer after', implode('', array_column($parts, 'text')));
    }

    public function testMarkupIsText(): void
    {
        self::assertSame(
            [['text' => '<b>', 'match' => false], ['text' => 'tiles', 'match' => true], ['text' => '</b>', 'match' => false]],
            ProjectSearchText::whole('<b>tiles</b>', ['tiles']),
        );
        self::assertSame("Offer\nGrey tiles, see the shop\nsnake_case", ProjectSearchText::withoutMarkdown("## Offer\n- **Grey** tiles, see [the shop](https://example.com/a_(b))\nsnake_case"));
    }
}
