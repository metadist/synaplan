<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Board;

use App\AI\StructuredOutput\Schema\ProjectBoardSchema;
use App\Service\Project\Board\ProjectBoardOp;
use App\Service\Project\Board\ProjectBoardReply;
use PHPUnit\Framework\TestCase;

/**
 * The extraction's answer is written by a model: what is not shaped as
 * asked is dropped, the rest is read.
 */
final class ProjectBoardReplyTest extends TestCase
{
    public function testAnEntryBecomesTheFieldsOfItsKind(): void
    {
        $ops = ProjectBoardReply::parse(self::reply([
            self::entry(['kind' => 'task', 'title' => 'Call the measurer', 'due' => '2026-12-21', 'contact' => 'Mr Vogt', 'waiting' => true, 'amount' => 5]),
            self::entry(['kind' => 'date', 'title' => 'Measuring', 'start' => '2026-12-22T10:00', 'repeat' => 'FREQ=WEEKLY;BYDAY=TU', 'due' => '2026-12-22']),
            self::entry(['kind' => 'cost', 'title' => 'Deposit', 'amount' => 8400, 'estimated' => false]),
        ]));

        self::assertCount(3, $ops);
        self::assertSame(['title' => 'Call the measurer', 'dueAt' => '2026-12-21', 'contact' => 'Mr Vogt', 'waiting' => true], $ops[0]->fields, 'a task takes no amount');
        self::assertSame(['title' => 'Measuring', 'startAt' => '2026-12-22T10:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU'], $ops[1]->fields, 'a date takes no due');
        self::assertSame(['title' => 'Deposit', 'amount' => 8400, 'estimated' => false], $ops[2]->fields);
        self::assertSame([ProjectBoardOp::ADD, 'stated', 'message', 'the words'], [$ops[0]->op, $ops[0]->said, $ops[0]->from, $ops[0]->quote]);
    }

    public function testTheCurrencyOfACostStandsBesideItsFields(): void
    {
        $ops = ProjectBoardReply::parse(self::reply([
            self::entry(['kind' => 'cost', 'title' => 'Move to Hamburg', 'amount' => 2560, 'estimated' => true, 'currency' => 'EUR']),
            self::entry(['kind' => 'cost', 'title' => 'Licence', 'amount' => 500, 'currency' => '$']),
            self::entry(['kind' => 'cost', 'title' => 'Caterer', 'amount' => 500, 'currency' => null]),
            self::entry(['kind' => 'cost', 'title' => 'Deposit', 'amount' => 100, 'currency' => 'TBD']),
            self::entry(['kind' => 'task', 'title' => 'Pay the deposit', 'currency' => 'EUR']),
        ]));

        self::assertSame(['EUR', 'USD', null, null, null], array_map(static fn (ProjectBoardOp $op): ?string => $op->currency, $ops));
        self::assertSame(['title' => 'Move to Hamburg', 'amount' => 2560, 'estimated' => true], $ops[0]->fields, 'the item itself has no field for it');
        self::assertContains('currency', ProjectBoardSchema::build()->schema['properties']['items']['items']['required']);
    }

    public function testATimeOfDayWrittenWithASpaceIsRead(): void
    {
        $ops = ProjectBoardReply::parse(self::reply([
            self::entry(['kind' => 'date', 'title' => 'Exam 2027-03-19 09:00', 'start' => '2027-03-19 09:00', 'end' => '2027-03-19']),
        ]));

        self::assertSame(['title' => 'Exam 2027-03-19 09:00', 'startAt' => '2027-03-19T09:00', 'endAt' => '2027-03-19'], $ops[0]->fields);
    }

    public function testTheAnswerMayBeFencedOrWrappedInWords(): void
    {
        $json = self::reply([self::entry(['kind' => 'note', 'title' => 'The niche is 560 x 590 mm'])]);

        self::assertCount(1, ProjectBoardReply::parse("```json\n".$json."\n```"));
        self::assertCount(1, ProjectBoardReply::parse('Here is the board: '.$json.' Done.'));
    }

    public function testWhatIsNoAnswerGivesNothing(): void
    {
        foreach (['', 'I could not find anything.', '[]', '{"items": "none"}', '{"memories": []}', '{"items": [}'] as $answer) {
            self::assertSame([], ProjectBoardReply::parse($answer), $answer);
        }
    }

    public function testABadEntryIsDroppedAndTheOthersAreKept(): void
    {
        $good = self::entry(['kind' => 'task', 'title' => 'Order the tiles']);
        $ops = ProjectBoardReply::parse(self::reply([
            self::entry(['kind' => 'reminder', 'title' => 'x']),
            self::entry(['op' => 'delete', 'title' => 'x']),
            self::entry(['said' => 'certain', 'title' => 'x']),
            self::entry(['from' => 'system', 'title' => 'x']),
            self::entry(['title' => null]),
            self::entry(['title' => ['nested']]),
            self::entry(['op' => 'add', 'ref' => 2, 'title' => 'an add names no item']),
            self::entry(['op' => 'update', 'ref' => null, 'title' => 'news needs its item']),
            self::entry(['op' => 'done', 'ref' => 0]),
            self::entry(['op' => 'update', 'ref' => '2; DROP TABLE']),
            'not an entry',
            $good,
        ]));

        self::assertCount(1, $ops);
        self::assertSame('Order the tiles', $ops[0]->fields['title']);
    }

    public function testNewsNamesItsItemByNumber(): void
    {
        $ops = ProjectBoardReply::parse(self::reply([
            self::entry(['op' => 'update', 'kind' => 'date', 'ref' => 3, 'title' => null, 'start' => '2026-12-23T09:00']),
            self::entry(['op' => 'done', 'kind' => 'task', 'ref' => '#4', 'title' => null]),
        ]));

        self::assertSame([3, 4], [$ops[0]->ref, $ops[1]->ref]);
        self::assertSame(['startAt' => '2026-12-23T09:00'], $ops[0]->fields, 'only what changes');
        self::assertSame([], $ops[1]->fields);
    }

    public function testTheAnswerHasTheFieldForWhatWasTurnedDownOnlyWhenAsked(): void
    {
        $plain = ProjectBoardSchema::build()->schema['properties']['items']['items'];
        $again = ProjectBoardSchema::build(true)->schema['properties']['items']['items'];

        self::assertArrayNotHasKey('again', $plain['properties']);
        self::assertNotContains('again', $plain['required']);
        self::assertSame(['type' => ['integer', 'null']], $again['properties']['again']);
        self::assertSame([...$plain['required'], 'again'], $again['required'], 'strict mode: every property is required');
    }

    public function testAnAddNamesTheEntryTurnedDownThatItMeans(): void
    {
        $ops = ProjectBoardReply::parse(self::reply([
            self::entry(['again' => 2]),
            self::entry(['again' => 'T3']),
            self::entry(['again' => null]),
            self::entry(['again' => 0]),
            self::entry(['again' => '2; DROP TABLE']),
            self::entry(['op' => 'done', 'ref' => 1, 'title' => null, 'again' => 2]),
        ]));

        self::assertSame([2, 3, null, null, null, null], array_map(static fn (ProjectBoardOp $op): ?int => $op->again, $ops), 'a number that names nothing leaves the entry in, without it');
    }

    public function testATitleLongerThanTheBoardTakesIsCut(): void
    {
        $ops = ProjectBoardReply::parse(self::reply([self::entry(['title' => str_repeat('a', 500), 'detail' => str_repeat('b', 5000)])]));

        self::assertSame(200, mb_strlen($ops[0]->fields['title']));
        self::assertSame(1000, mb_strlen($ops[0]->fields['detail']));
    }

    /**
     * @param array<string, mixed> $with
     *
     * @return array<string, mixed>
     */
    private static function entry(array $with): array
    {
        return [...['op' => 'add', 'kind' => 'task', 'ref' => null, 'said' => 'stated', 'from' => 'message', 'quote' => 'the words', 'title' => 'A task'], ...$with];
    }

    public function testAListWrittenAsATextThatHoldsTheAnswerAgainIsRead(): void
    {
        $inner = self::reply([['op' => 'add', 'kind' => 'task', 'said' => 'stated', 'from' => 'message', 'quote' => 'call the notary', 'title' => 'Call the notary']]);

        self::assertCount(1, ProjectBoardReply::parse((string) json_encode(['items' => $inner])));
        self::assertCount(1, ProjectBoardReply::parse((string) json_encode(['items' => json_encode(json_decode($inner, true)['items'])])));
        self::assertSame([], ProjectBoardReply::parse('{"items": "[1, 2"}'));
    }

    /**
     * @param list<mixed> $items
     */
    private static function reply(array $items): string
    {
        return (string) json_encode(['items' => $items]);
    }
}
