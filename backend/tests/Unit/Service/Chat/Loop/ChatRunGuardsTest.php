<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatLoopPrompt;
use App\Service\Chat\Loop\ChatLoopTools;
use App\Service\Chat\Loop\ChatRunCostGuard;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunModelFailed;
use App\Service\Chat\Loop\ChatRunRates;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunSecondTry;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStatus;
use App\Service\Chat\Loop\ChatRunWrapUp;

/**
 * The two guards of a chat run (03 §1.3 and §1.4): the payer's monthly
 * budget, the only amount that ends a run (§0 #170), and circle detection.
 * Both end the run with an answer, never with a bare stop.
 */
final class ChatRunGuardsTest extends ChatLoopCase
{
    private const CALL_COST = 20_000;

    protected function setUp(): void
    {
        parent::setUp();
        // One micro-dollar per character sent, and a full answer costs as much as a working call.
        $this->rates = new ChatRunRates(1.0, self::CALL_COST);
    }

    public function testACostLimitEndsWithAnAnswerThatSaysWhy(): void
    {
        // $0.05 left; each call costs $0.02. A second working call would leave
        // too little for the wrap-up after it, so the run wraps up instead.
        $model = $this->model(new ScriptedChatRunModel(
            $this->search('a'),
            new ChatRunReply('The release fixed the login.', [], self::CALL_COST),
        ));
        $state = $this->open();
        $this->leftThisMonth(50_000, $state);

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::PayerEmpty, $stored->end);
        self::assertSame(ChatRunStatus::BudgetUsed, $stored->status);
        self::assertSame(ChatRunEnd::PayerEmpty, $stored->wrapUp);
        self::assertSame(ChatRunWrapUp::opening(ChatRunEnd::PayerEmpty, 'de')."\n\nThe release fixed the login.", $stored->answer);
        // One working call, then the wrap-up instead of the second.
        self::assertCount(2, $model->calls);
        self::assertSame([], $model->calls[1]['tools']);
        $last = $model->calls[1]['messages'][\count($model->calls[1]['messages']) - 1];
        self::assertSame(ChatRunWrapUp::instruction(ChatRunEnd::PayerEmpty), $last['content']);
        // Calls that cost what was estimated stay within what is left.
        self::assertLessThanOrEqual(50_000, $stored->costMicro);
        self::assertContains(ChatRunEvents::WRAP_UP, $this->eventNames($state->runId));
    }

    public function testAWrapUpThatFailsStillDeliversWhatTheRunSaid(): void
    {
        $this->model(new ScriptedChatRunModel(
            new ChatRunReply('Looking it up.', [['id' => 'call_1', 'name' => 'web_search', 'args' => ['query' => 'a']]], self::CALL_COST),
            new ChatRunModelFailed('down'),
        ));
        $state = $this->open();
        $this->leftThisMonth(30_000, $state);

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::PayerEmpty, $stored->end);
        self::assertSame(ChatRunWrapUp::opening(ChatRunEnd::PayerEmpty, 'de')."\n\nLooking it up.", $stored->answer);
    }

    public function testARunEndedAtItsCostLimitIsStillChecked(): void
    {
        $this->tools->results['web_search'] = "[1] Changelog\nURL: https://example.com/changelog\nDescription: Release 4.2 fixed the login.\n";
        $this->model(new ScriptedChatRunModel(
            $this->search('a'),
            new ChatRunReply('Release 4.2 fixed the login for everyone [Changelog](https://example.com/changelog).', [], self::CALL_COST),
        ));
        $state = $this->open();
        $this->leftThisMonth(30_000, $state);

        $this->drain();

        self::assertSame(ChatRunEnd::PayerEmpty, $this->stored($state->runId)->end);
        self::assertContains(ChatRunEvents::CHECKED, $this->eventNames($state->runId));
    }

    public function testAModelWithoutAPriceIsNotStoppedByTheCostLimit(): void
    {
        $this->rates = null;
        $calls = [];
        for ($i = 0; $i < 10; ++$i) {
            $calls[] = new ChatRunReply('', [['id' => 'call_'.$i, 'name' => 'web_search', 'args' => ['query' => 'q'.$i]]], 0);
        }
        $this->tools->echo = true;
        $this->model(new ScriptedChatRunModel(...[...$calls, new ChatRunReply('Done.', [], 0)]));
        $state = $this->open();
        $this->leftThisMonth(1_000, $state);

        $this->drain(40);

        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    public function testWith98PercentOfTheMonthUsedARunWorksOnTheLast20CentsAndWrapsUpOnlyAtTheEnd(): void
    {
        // $10 a month, but only $0.20 left.
        [$end, $calls, $cost] = $this->runOnBudget(200_000);

        self::assertSame(ChatRunEnd::PayerEmpty, $end);
        // It works with the 20 cents instead of stopping at once.
        self::assertGreaterThanOrEqual(8, $calls);
        self::assertGreaterThanOrEqual(150_000, $cost);
        // And stays within what is left: each working call leaves room for the wrap-up.
        self::assertLessThanOrEqual(200_000, $cost);
    }

    public function testARunSpendsPastWhatTheOldShareOfTenPercentAllowedAndGoesOn(): void
    {
        // $10 left this month: the old share of 10 % stopped a run at $1; this one spends $3 and answers.
        [$end, $calls, $cost] = $this->runOnBudget(10_000_000, 100_000, 30);

        self::assertSame(ChatRunEnd::Answered, $end);
        self::assertSame(31, $calls);
        self::assertSame(3_100_000, $cost);
    }

    public function testAPlanWithoutAMonthlyBudgetIsNeverStoppedForCost(): void
    {
        $state = $this->openWorking(30, 100_000);

        $this->drain(1_000);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame(3_100_000, $stored->costMicro);
        self::assertFalse($stored->budgetNudged);
    }

    public function testNearTheLimitTheModelIsToldOnceToFinishUp(): void
    {
        $state = $this->openWorking(30);
        $this->leftThisMonth(200_000, $state);

        $this->drain(60);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::PayerEmpty, $stored->end);
        $told = array_keys(array_filter($stored->messages, static fn (array $m): bool => ChatRunCostGuard::NEARLY_USED === $m['content']));
        self::assertCount(1, $told);
        // Told before the end, with working steps still to come.
        self::assertLessThan(\count($stored->messages) - 2, $told[0]);
    }

    public function testAfterBeingToldToFinishUpTextWithoutAToolCallIsTheAnswer(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('', [['id' => 'plan_1', 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Search', 'state' => 'in_progress'], ['text' => 'Compare', 'state' => 'pending']]]]], self::CALL_COST),
            $this->search('a'),
            new ChatRunReply('Here is what I have: the login was fixed.', [], self::CALL_COST),
        ));
        $state = $this->open();
        // Room for two working calls with the wrap-up after them; told to finish up before the third.
        $this->leftThisMonth(90_000, $state);

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertTrue($stored->budgetNudged);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('Here is what I have: the login was fixed.', $stored->answer);
        // No call to go on with the plan, and none for a summary.
        self::assertCount(3, $model->calls);
    }

    public function testAnAnswerAlreadyWrittenAtTheLimitIsDeliveredWithoutAWrapUpCall(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('', [['id' => 'plan_1', 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Search', 'state' => 'in_progress'], ['text' => 'Compare', 'state' => 'pending']]]]], self::CALL_COST),
            new ChatRunReply($this->answerText(), [], 30_000),
        ));
        $state = $this->open();
        // The second call still fits without the nudge; after it the run is at the limit.
        $this->leftThisMonth(80_000, $state);

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::PayerEmpty, $stored->end);
        self::assertSame(ChatRunEnd::PayerEmpty, $stored->wrapUp);
        self::assertSame(ChatRunWrapUp::opening(ChatRunEnd::PayerEmpty, 'de')."\n\n".$this->answerText(), $stored->answer);
        self::assertCount(2, $model->calls);
    }

    public function testAnAnswerWrittenWithAPlanUpdateAtTheLimitIsDeliveredToo(): void
    {
        $done = ['id' => 'plan_2', 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Search', 'state' => 'done'], ['text' => 'Compare', 'state' => 'pending']]]];
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('', [['id' => 'plan_1', 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Search', 'state' => 'in_progress'], ['text' => 'Compare', 'state' => 'pending']]]]], self::CALL_COST),
            new ChatRunReply($this->answerText(), [$done], 30_000),
        ));
        $state = $this->open();
        $this->leftThisMonth(70_000, $state);

        $this->drain();

        self::assertSame(ChatRunWrapUp::opening(ChatRunEnd::PayerEmpty, 'de')."\n\n".$this->answerText(), $this->stored($state->runId)->answer);
        self::assertCount(2, $model->calls);
    }

    /** Only the question what the answer lacks was left. The answer stands there already, so no sentence and no second copy goes below it. */
    public function testAnAnswerThatWorkedOffThePlanAtTheLimitEndsTheRunAsItStands(): void
    {
        $plan = static fn (string $state): array => ['id' => 'plan_'.$state, 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Compare', 'state' => $state]]]];
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('', [$plan('in_progress')], self::CALL_COST),
            new ChatRunReply($this->answerText(), [$plan('done')], 30_000),
        ));
        $state = $this->open();
        $this->leftThisMonth(70_000, $state);

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertCount(2, $model->calls);
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame($this->answerText(), ChatRunDelivery::text($stored));
    }

    public function testAShortNoteBeforeASearchAtTheLimitStillGetsTheWrapUpCall(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            $this->search('a'),
            new ChatRunReply('Now I read the changelog.', [['id' => 'call_b', 'name' => 'web_search', 'args' => ['query' => 'b']]], 30_000),
            new ChatRunReply('The release fixed the login.', [], self::CALL_COST),
        ));
        $state = $this->open();
        $this->leftThisMonth(70_000, $state);

        $this->drain();

        self::assertSame(ChatRunWrapUp::opening(ChatRunEnd::PayerEmpty, 'de')."\n\nThe release fixed the login.", $this->stored($state->runId)->answer);
        self::assertCount(3, $model->calls);
    }

    /**
     * A note about the cost behind the tool results became the answer: the
     * model wrote about the budget instead of what the person asked.
     */
    public function testFarFromTheLimitAWorkingCallEndsOnTheToolResultAndNamesNoBudget(): void
    {
        $model = $this->model(new ScriptedChatRunModel($this->search('a'), $this->search('b'), ScriptedChatRunModel::says('Done.')));
        $state = $this->open();
        $this->leftThisMonth(10_000_000, $state);

        $this->drain();

        self::assertCount(3, $model->calls);
        foreach (\array_slice($model->calls, 1) as $call) {
            self::assertSame('tool', $call['messages'][\count($call['messages']) - 1]['role']);
            self::assertStringNotContainsStringIgnoringCase('budget', (string) json_encode(\array_slice($call['messages'], 1)));
        }
        self::assertSame('Done.', $this->stored($state->runId)->answer);
    }

    /**
     * The chat prompt answers in the language of the latest user message. From
     * the second call on that can be one of the run's English notes, and runs
     * with a tool answered a German question in English and replied to the note
     * ("No further steps are needed.").
     */
    public function testACallAfterAToolKeepsThePersonsLanguageAboveTheEnglishNotes(): void
    {
        $model = $this->model(new ScriptedChatRunModel($this->search('a'), ScriptedChatRunModel::says('Fertig.')));
        $state = $this->open('Was hat sich im Release geändert?');
        $this->leftThisMonth(70_000, $state);

        $this->drain();

        $messages = $model->calls[1]['messages'];
        self::assertSame(['role' => 'user', 'content' => ChatRunCostGuard::NEARLY_USED], $messages[\count($messages) - 1]);
        $system = (string) $messages[0]['content'];
        self::assertSame('system', $messages[0]['role']);
        self::assertStringContainsString(ChatLoopPrompt::language('de'), $system);
        self::assertStringContainsString('The person writes in German. Write your final answer and every question for the person in German', $system);
        self::assertStringContainsString(ChatLoopPrompt::NOTES_ARE_NOT_THE_PERSON, $system);
    }

    public function testASearchThatAlwaysSaysTheSameIsNudgedGetsOneFreshStartAndIsThenWrappedUp(): void
    {
        $this->tools->results['web_search'] = 'The same three links again.';
        $calls = [];
        for ($i = 0; $i < 19; ++$i) {
            $calls[] = $this->search('query '.$i);
        }
        $model = $this->model(new ScriptedChatRunModel(...[...$calls, ScriptedChatRunModel::says('Here is what the search gave.')]));
        $state = $this->open();

        $this->drain(40);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Circling, $stored->end);
        self::assertSame(ChatRunStatus::Completed, $stored->status);
        self::assertStringStartsWith(ChatRunWrapUp::opening(ChatRunEnd::Circling, 'de'), (string) $stored->answer);
        // The nudge and the fresh start; the third time is the wrap-up.
        self::assertSame(2, $this->times($state->runId, ChatRunEvents::CIRCLING));
        self::assertSame(1, $this->nudges($stored));
        self::assertTrue($stored->retried);
        self::assertContains(ChatRunSecondTry::CIRCLING, array_column($stored->messages, 'content'));
        // Six steps without anything new, the nudge, six more, the fresh start, six more, then the wrap-up.
        self::assertCount(20, $model->calls);
    }

    public function testAToolThatAlwaysFailsIsNudgedGetsOneFreshStartAndIsThenWrappedUp(): void
    {
        $this->tools->fails = ['web_search'];
        $calls = [];
        for ($i = 0; $i < 15; ++$i) {
            $calls[] = $this->search('query '.$i);
        }
        $model = $this->model(new ScriptedChatRunModel(...[...$calls, ScriptedChatRunModel::says('The search does not work right now.')]));
        $state = $this->open();

        $this->drain(40);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Circling, $stored->end);
        self::assertSame(1, $this->nudges($stored));
        self::assertStringContainsString('tool calls failed', $this->nudgeText($stored));
        self::assertCount(16, $model->calls);
    }

    public function testAFreshStartThatFindsSomethingNewFinishesTheRun(): void
    {
        $this->tools->results['web_search'] = 'The same three links again.';
        $calls = [];
        for ($i = 0; $i < 13; ++$i) {
            $calls[] = $this->search('query '.$i);
        }
        $this->model(new ScriptedChatRunModel(...[...$calls, ScriptedChatRunModel::says('The login was fixed in 4.2.')]));
        $state = $this->open();

        $this->drain(40);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('The login was fixed in 4.2.', $stored->answer);
        self::assertTrue($stored->retried);
        self::assertNotContains(ChatRunEvents::WRAP_UP, $this->eventNames($state->runId));
    }

    public function testTheSameCallThreeTimesIsNamedInTheNudge(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            $this->search('Release Notes'),
            $this->search('release  notes '),
            $this->search('release notes'),
            ScriptedChatRunModel::says('The notes say the login was fixed.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('The notes say the login was fixed.', $stored->answer);
        self::assertStringContainsString('called web_search with the same input 3 times', $this->nudgeText($stored));
        self::assertCount(4, $model->calls);
    }

    public function testARunThatKeepsFindingSomethingNewIsNeverStopped(): void
    {
        $this->tools->echo = true;
        $calls = [];
        for ($i = 0; $i < 200; ++$i) {
            $calls[] = new ChatRunReply('', [['id' => 'call_'.$i, 'name' => 'web_search', 'args' => ['query' => 'page '.$i]]], 1_000);
        }
        $model = $this->model(new ScriptedChatRunModel(...[...$calls, ScriptedChatRunModel::says('All 200 pages read.')]));
        $state = $this->open();

        $this->drain(500);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame(201, $stored->steps);
        self::assertCount(201, $model->calls);
        self::assertSame(0, $this->times($state->runId, ChatRunEvents::CIRCLING));
    }

    private function search(string $query, int $cost = self::CALL_COST): ChatRunReply
    {
        return new ChatRunReply('', [['id' => 'call_'.md5($query), 'name' => 'web_search', 'args' => ['query' => $query]]], $cost);
    }

    private function answerText(): string
    {
        return trim('Release 4.2 fixed the login for everyone. '.str_repeat('It also changed how sessions expire after a password reset. ', 10));
    }

    /** A run of searches that each find something new, then an answer. */
    private function openWorking(int $searches, int $cost = self::CALL_COST): ChatRunState
    {
        $this->tools->echo = true;
        $calls = [];
        for ($i = 0; $i < $searches; ++$i) {
            $calls[] = $this->search('page '.$i, $cost);
        }
        $this->model(new ScriptedChatRunModel(...[...$calls, new ChatRunReply('Here is what I found.', [], $cost)]));

        return $this->open();
    }

    /** What is left of the month, shrinking with what this run spends. */
    private function leftThisMonth(int $left, ChatRunState $state): void
    {
        $this->budget->leftMicro = $left;
        $this->budget->spent = fn (): int => $this->stored($state->runId)->costMicro;
    }

    /**
     * One run on what is left of the month.
     *
     * @return array{0: ChatRunEnd|null, 1: int, 2: int} how it ended, its model calls and its cost
     */
    private function runOnBudget(int $left, int $cost = self::CALL_COST, ?int $searches = null): array
    {
        $state = $this->openWorking($searches ?? intdiv($left, $cost) + 5, $cost);
        $this->leftThisMonth($left, $state);

        $this->drain(1_000);
        $stored = $this->stored($state->runId);

        return [$stored->end, $stored->steps, $stored->costMicro];
    }

    private function times(string $runId, string $event): int
    {
        return \count(array_filter($this->eventNames($runId), static fn (string $name): bool => $name === $event));
    }

    private function nudges(ChatRunState $state): int
    {
        return \count(array_filter($state->messages, static fn (array $m): bool => 'user' === $m['role'] && str_starts_with((string) $m['content'], 'You are going in circles')));
    }

    private function nudgeText(ChatRunState $state): string
    {
        foreach ($state->messages as $message) {
            if ('user' === $message['role'] && str_starts_with((string) $message['content'], 'You are going in circles')) {
                return (string) $message['content'];
            }
        }

        return '';
    }
}
