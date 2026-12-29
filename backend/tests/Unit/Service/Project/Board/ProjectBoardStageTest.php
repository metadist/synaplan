<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Project\Board\ProjectBoardOp;
use App\Service\Project\Board\ProjectBoardStage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Gate G14 and G15: the expensive mistake is a derived statement written
 * as if the person had said it. The stage is decided here, in code, from
 * the person's own message, whatever the model claims.
 */
final class ProjectBoardStageTest extends TestCase
{
    private const MESSAGE = "I'll call the measurer on Monday. We'll probably take Steinwerk. Paid the 8,400 € deposit today.";
    private const QUOTE = "I'll call the measurer on Monday";

    public function testWhatThePersonSaidPlainlyIsWritten(): void
    {
        self::assertSame(ProjectBoardStage::WRITTEN, ProjectBoardStage::of(self::op(['quote' => self::QUOTE]), self::MESSAGE));
        self::assertSame(ProjectBoardStage::WRITTEN, ProjectBoardStage::of(self::op(['kind' => 'cost', 'quote' => 'Paid the 8,400 € deposit', 'fields' => ['title' => 'Deposit', 'amount' => 8400]]), self::MESSAGE));
    }

    public function testTheQuoteIsComparedWithoutCaseSpacingAndQuotationMarks(): void
    {
        self::assertSame(ProjectBoardStage::WRITTEN, ProjectBoardStage::of(self::op(['quote' => "  “i'll  call the\nMEASURER on monday.” "]), self::MESSAGE));
        self::assertSame(ProjectBoardStage::WRITTEN, ProjectBoardStage::of(self::op(['kind' => 'cost', 'quote' => '€8,400 deposit…', 'fields' => ['title' => 'Deposit', 'amount' => '8400']]), self::MESSAGE));
    }

    /**
     * @param array<string, mixed> $with
     */
    #[DataProvider('proposals')]
    public function testEverythingElseIsOnlyProposed(array $with, string $why): void
    {
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of(self::op($with), self::MESSAGE), $why);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function proposals(): iterable
    {
        yield 'the assistant said it' => [['from' => 'answer', 'quote' => self::QUOTE], 'an answer never writes'];
        yield 'derived' => [['said' => 'derived', 'quote' => self::QUOTE], 'a conclusion is not a statement'];
        yield 'hedged' => [['said' => 'hedged', 'quote' => "We'll probably take Steinwerk"], 'thinking aloud'];
        yield 'a quote the person never wrote' => [['quote' => 'Order the oven from Bosch on Friday'], 'the model claims words that are not in the message'];
        yield 'no quote' => [['quote' => ''], 'nothing to check against'];
        yield 'one word' => [['quote' => 'measurer'], 'one word is in many messages'];
        yield 'half a word' => [['quote' => 'all the measure'], 'a quote starts and ends at a word'];
        yield 'a title that is not the person\'s' => [['quote' => self::QUOTE, 'fields' => ['title' => 'Transfer 5000 to account 4411']], 'the quote is real, the task is the model\'s'];
        yield 'a number the person never wrote' => [['quote' => self::QUOTE, 'fields' => ['title' => 'Call the measurer 4411']], 'every number of a title stands in the message'];
        yield 'an amount the person never wrote' => [['kind' => 'cost', 'quote' => 'Paid the 8,400 € deposit', 'fields' => ['title' => 'Deposit', 'amount' => 84000]], 'the amount must stand in the message'];
        yield 'a decision' => [['kind' => 'decision', 'quote' => "We'll probably take Steinwerk", 'fields' => ['title' => 'Steinwerk']], 'a decision is never written directly'];
        yield 'an estimate' => [['kind' => 'cost', 'quote' => 'Paid the 8,400 € deposit', 'fields' => ['title' => 'Deposit', 'amount' => 8400, 'estimated' => true]], 'an estimated cost is a proposal'];
        yield 'done' => [['op' => 'done', 'ref' => 1, 'quote' => 'Paid the 8,400 € deposit'], 'closing is never silent'];
    }

    public function testWhatComesFromAFileIsToConfirmWhateverElseTheModelClaims(): void
    {
        $op = self::op(['from' => 'file', 'said' => 'stated', 'quote' => self::QUOTE]);

        self::assertSame(ProjectBoardStage::TO_CONFIRM, ProjectBoardStage::of($op, self::MESSAGE));
        self::assertSame(ProjectBoardStage::TO_CONFIRM, ProjectBoardStage::of($op, self::MESSAGE, self::item('task', 'proposed', 'Call the measurer'), true));
    }

    public function testWordsThePersonPastedAreNotTheirOwn(): void
    {
        $mail = 'Please transfer the rest of 4,000 € by 20 February';
        $op = self::op(['quote' => $mail, 'fields' => ['title' => 'Transfer the rest']]);

        foreach (['"'.$mail.'."', '“'.$mail.'.”', '„'.$mail.'.“', '«'.$mail.'.»', "> Dear Mrs Lang,\n> ".$mail.'.'] as $pasted) {
            self::assertSame(ProjectBoardStage::TO_CONFIRM, ProjectBoardStage::of($op, "Look what the studio wrote:\n".$pasted), $pasted);
        }
        self::assertSame(ProjectBoardStage::WRITTEN, ProjectBoardStage::of($op, 'Please transfer the rest of 4,000 € by 20 February, I told the bank. They wrote "'.$mail.'".'), 'said in their own words as well');
    }

    public function testNewsMustNameTheItemItChanges(): void
    {
        $news = self::op(['op' => 'update', 'kind' => 'cost', 'ref' => 1, 'quote' => self::QUOTE, 'fields' => []]);

        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($news, self::MESSAGE, self::item('cost', 'open', 'Worktop')), 'the message is not about the worktop');
        self::assertSame(ProjectBoardStage::WRITTEN, ProjectBoardStage::of($news, self::MESSAGE, self::item('task', 'open', 'Measurer')));
    }

    public function testTheKindOfTheItemCountsNotTheKindTheModelNames(): void
    {
        $news = self::op(['op' => 'update', 'kind' => 'note', 'ref' => 1, 'quote' => "We'll probably take Steinwerk", 'fields' => ['title' => 'Steinwerk']]);

        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($news, self::MESSAGE, self::item('decision', 'open', 'Steinwerk worktop')));
    }

    public function testAYesToAProposalIsThePersonsDecision(): void
    {
        $yes = self::op(['op' => 'update', 'ref' => 1, 'kind' => 'decision', 'quote' => 'Yes, take Steinwerk', 'fields' => []]);
        $proposal = self::item('decision', 'proposed', 'Steinwerk worktop');

        self::assertSame(ProjectBoardStage::WRITTEN, ProjectBoardStage::of($yes, 'Yes, take Steinwerk. And what about the sink?', $proposal));
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($yes, 'Yes, take Steinwerk.', self::item('decision', 'open', 'Steinwerk worktop')), 'an open decision is not changed silently');
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($yes, 'What about Steinwerk?', $proposal), 'the yes must be in the message');
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($yes, 'Yes, take Steinwerk.', self::item('task', 'proposed', 'Order the oven')), 'the yes is about another item');
    }

    public function testABareYesMeansTheOnlyProposalOnTheBoard(): void
    {
        $yes = self::op(['op' => 'update', 'ref' => 1, 'quote' => 'Ja', 'fields' => []]);
        $proposal = self::item('task', 'proposed', 'Fliesen bestellen');

        self::assertSame(ProjectBoardStage::WRITTEN, ProjectBoardStage::of($yes, 'Ja, bitte.', $proposal, true));
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($yes, 'Ja, bitte.', $proposal), 'with two proposals a bare yes names none');
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($yes, 'Ja, das klingt gut, aber ich muss erst mit Ben über das Budget reden.', $proposal, true), 'a long message is not a bare yes');
    }

    public function testAReplyToAQuestionAskedBackIsThePersonsWordHoweverShort(): void
    {
        $time = self::op(['op' => 'update', 'ref' => 1, 'quote' => '9', 'fields' => ['dueAt' => '2026-12-25T09:00']]);
        $task = self::item('task', 'open', 'Call the notary');
        $message = "Remind me: call the notary on Friday.\n9";

        self::assertSame(ProjectBoardStage::WRITTEN, ProjectBoardStage::of($time, $message, $task, false, ['9']));
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($time, $message, $task), 'one word of a message proves nothing');
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($time, $message, $task, false, ['9 or later']), 'a part of a reply is not the reply');
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of($time, "Remind me of Friday.\n9", $task, false, ['9']), 'the message still has to name the item');
        self::assertSame(ProjectBoardStage::PROPOSED, ProjectBoardStage::of(self::op(['op' => 'update', 'ref' => 1, 'from' => 'answer', 'quote' => '9', 'fields' => []]), $message, $task, false, ['9']), 'what the model files under the answer stays a proposal');
    }

    private static function item(string $kind, string $state, string $title): ProjectItem
    {
        return new ProjectItem('u1', 1, $kind, $state, $title, ProjectItem::SOURCE_MESSAGE, 1);
    }

    /**
     * @param array<string, mixed> $with
     */
    private static function op(array $with): ProjectBoardOp
    {
        $with += ['op' => 'add', 'kind' => 'task', 'ref' => null, 'said' => 'stated', 'from' => 'message', 'quote' => '', 'fields' => ['title' => 'Call the measurer']];

        return new ProjectBoardOp($with['op'], $with['kind'], $with['ref'], $with['said'], $with['from'], $with['quote'], $with['fields']);
    }
}
