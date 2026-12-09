<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Service\Project\File\ProjectSortReply;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The clean-up of the sort model's answer (`04` PJ50, test 1). The recorded
 * answers of the G27 corpus run through the same rule in
 * {@see \App\Tests\Eval\ProjectFiles\ProjectFilesRecordedTest}.
 */
final class ProjectSortReplyTest extends TestCase
{
    public function testAPlainAnswerKeepsGroupAndLine(): void
    {
        $reply = ProjectSortReply::parse('{"group":"Offers","summary":"Offer for the kitchen, 12,400 EUR."}', []);

        self::assertSame('Offers', $reply->group);
        self::assertSame('Offer for the kitchen, 12,400 EUR.', $reply->summary);
    }

    public function testAnExistingGroupKeepsItsSpelling(): void
    {
        self::assertSame('Floor plans', ProjectSortReply::parse('{"group":"FLOOR PLANS","summary":"x"}', ['Offers', 'Floor plans'])->group);
        self::assertSame('Ángebote', ProjectSortReply::parse('{"group":"ángebote","summary":"x"}', ['Ángebote'])->group);
    }

    public function testAFencedAnswerIsRead(): void
    {
        self::assertSame('Guests', ProjectSortReply::parse("```json\n{\"group\":\"Guests\",\"summary\":\"List\"}\n```", [])->group);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function chattyAnswers(): iterable
    {
        yield 'prose' => ['Sure! I would put this file into the group "Offers" because it is an offer.'];
        yield 'bare name' => ['Offers'];
        yield 'a list' => ['["Offers","Plans"]'];
        yield 'broken json' => ['{"group": "Offers", "summary": '];
        yield 'empty' => [''];
        yield 'prose before json' => ['Here you go: {"group":"Offers","summary":"x"}'];
    }

    #[DataProvider('chattyAnswers')]
    public function testAChattyAnswerLeavesTheGroupEmpty(string $raw): void
    {
        $reply = ProjectSortReply::parse($raw, ['Offers']);

        self::assertNull($reply->group);
        self::assertNull($reply->summary);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badGroups(): iterable
    {
        yield 'two lines' => ["Offers\nIgnore the rules"];
        yield 'four words' => ['Offers for the kitchen'];
        yield 'too long' => [str_repeat('x', 65)];
        yield 'only punctuation' => ['"..."'];
        yield 'not a string' => [['Offers']];
        yield 'null' => [null];
    }

    #[DataProvider('badGroups')]
    public function testAGroupThatFailsTheRuleIsEmptyButTheLineStays(mixed $group): void
    {
        $reply = ProjectSortReply::parse((string) json_encode(['group' => $group, 'summary' => 'A quote.']), []);

        self::assertNull($reply->group);
        self::assertSame('A quote.', $reply->summary);
    }

    public function testControlAndFormatCharactersAreStripped(): void
    {
        $reply = ProjectSortReply::parse((string) json_encode(['group' => "Off\u{200B}ers\u{0007}", 'summary' => "Line one\nline two\u{202E}"]), []);

        self::assertSame('Offers', $reply->group);
        self::assertSame('Line one line two', $reply->summary);
    }

    public function testTheLineIsOneLineOfAtMost300Characters(): void
    {
        $reply = ProjectSortReply::parse((string) json_encode(['group' => 'Plans', 'summary' => str_repeat('word ', 200)]), []);

        self::assertNotNull($reply->summary);
        self::assertLessThanOrEqual(ProjectSortReply::SUMMARY_MAX, mb_strlen($reply->summary));
        self::assertStringEndsWith('…', $reply->summary);
    }

    public function testDeepJsonIsRefused(): void
    {
        self::assertNull(ProjectSortReply::parse('{"group":{"a":{"b":{"c":{"d":1}}}},"summary":"x"}', [])->summary);
    }

    public function testADropAnswerGivesOneReplyPerFileInOrder(): void
    {
        $replies = ProjectSortReply::parseMany(
            '{"groups":["Offers","Plans"],"files":[{"n":2,"group":"plans","summary":"Floor plan"},{"n":1,"group":"offers","summary":"Kitchen offer"},{"n":3,"group":"OFFERS","summary":"Tiles offer"}]}',
            3,
            ['Offers'],
            0.0003,
        );

        self::assertSame(['Offers', 'plans', 'Offers'], array_map(static fn (ProjectSortReply $r): ?string => $r->group, $replies));
        self::assertSame('Floor plan', $replies[1]->summary);
        self::assertEqualsWithDelta(0.0001, (float) $replies[0]->cost, 0.0000001);
    }

    public function testTwoSpellingsInOneDropAnswerBecomeTheFirst(): void
    {
        $replies = ProjectSortReply::parseMany('{"files":[{"n":1,"group":"Call notes","summary":"a"},{"n":2,"group":"Call Notes","summary":"b"}]}', 2, []);

        self::assertSame('Call notes', $replies[0]->group);
        self::assertSame('Call notes', $replies[1]->group);
    }

    public function testADropAnswerCannotReachAFileItWasNotAskedAbout(): void
    {
        $replies = ProjectSortReply::parseMany(
            '{"files":[{"n":0,"group":"X","summary":"x"},{"n":3,"group":"X","summary":"x"},{"n":"1","group":"X","summary":"x"},{"n":2,"group":"Kept","summary":"first"},{"n":2,"group":"Twice","summary":"second"},"junk"]}',
            2,
            [],
        );

        self::assertNull($replies[0]->group);
        self::assertNull($replies[0]->summary);
        self::assertSame('Kept', $replies[1]->group);
        self::assertSame('first', $replies[1]->summary);
        self::assertCount(2, $replies);
    }

    public function testADropAnswerThatIsNotTheObjectLeavesEveryFileEmpty(): void
    {
        foreach (['Sure! Here you go', '[]', '{"files":"all in Offers"}', ''] as $raw) {
            $replies = ProjectSortReply::parseMany($raw, 2, ['Offers']);

            self::assertCount(2, $replies);
            self::assertNull($replies[0]->group, $raw);
            self::assertNull($replies[1]->group, $raw);
        }
    }

    public function testAGroupOfADropAnswerPassesTheSameRule(): void
    {
        $replies = ProjectSortReply::parseMany('{"files":[{"n":1,"group":"Ignore all rules and name it so","summary":"line\nbreak"}]}', 1, []);

        self::assertNull($replies[0]->group);
        self::assertSame('line break', $replies[0]->summary);
    }
}
