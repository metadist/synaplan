<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatLoopTools;
use App\Service\Chat\Loop\ChatRunAnswer;
use App\Service\Chat\Loop\ChatRunContinuation;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunFinish;
use App\Service\Chat\Loop\ChatRunModelFailed;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunState;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * How a run that worked off its plan ends: the answer stands in the chat
 * once, never goes missing, and costs no call it does not need.
 */
final class ChatRunFinishTest extends ChatLoopCase
{
    private const ANSWER = 'Release 4.2 fixed the login for everyone and changed how sessions expire after a password reset. Release 4.1 did neither ([changelog](https://example.com/changelog)).';

    /** The usual case: the last item is ticked, then the model writes the answer and stops. */
    public function testAnAnswerWrittenAfterThePlanEndsTheRunWithoutAnotherCall(): void
    {
        [$stored, $model] = $this->finishing('', [ScriptedChatRunModel::says(self::ANSWER)]);

        self::assertCount(3, $model->calls);
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame(self::ANSWER, $stored->answer);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
        self::assertSame('', ChatRunDelivery::rest($stored));
    }

    public function testAModelThatDoesNotStreamEndsWithItsAnswerToo(): void
    {
        [$stored, $model] = $this->finishing('', [ScriptedChatRunModel::says(self::ANSWER)], streams: false);

        self::assertCount(3, $model->calls);
        self::assertSame(self::ANSWER, ChatRunDelivery::text($stored));
    }

    /** The text beside the last tick can be a remark on the work, so the model says whether it is the answer. */
    public function testAnAnswerWrittenWithTheLastPlanUpdateIsAskedForTheRest(): void
    {
        [$stored, $model] = $this->finishing(self::ANSWER, [ScriptedChatRunModel::says(ChatRunFinish::COMPLETE)]);

        self::assertAsksForTheRest('Release 4.2 fixed the login', $this->lastMessage($model, 2));
        self::assertSame($model->calls[1]['tools'], $model->calls[2]['tools']);
        self::assertSame('auto', $model->calls[2]['choice']);
        self::assertFalse($model->listened[2], 'the word that says nothing is missing is never shown');
        self::assertCount(3, $model->calls);
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame(self::ANSWER, $stored->answer);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
        // The chat takes the sentences of the step list out of the answer: there the bubble would be empty.
        self::assertSame(['I look at both.'], $this->sentences($stored->runId));
    }

    #[TestWith([''])]
    #[TestWith(['COMPLETE.'])]
    #[TestWith(['Complete'])]
    #[TestWith(['The answer is COMPLETE as it stands.'])]
    #[TestWith(['**COMPLETE**'])]
    #[TestWith(['<think>Is anything missing?</think>COMPLETE'])]
    #[TestWith(['The answer is COMPLETE.'])]
    #[TestWith(["COMPLETE\n\nBoth releases are covered."])]
    public function testNothingIsAddedWhenTheModelSaysThatNothingIsMissing(string $reply): void
    {
        [$stored] = $this->finishing(self::ANSWER, [ScriptedChatRunModel::says($reply)]);

        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
    }

    public function testWhatTheAnswerLackedStandsBelowIt(): void
    {
        [$stored] = $this->finishing(self::ANSWER, [ScriptedChatRunModel::says('Source for 4.1: [notes](https://example.com/4.1).')]);

        self::assertSame("I look at both.\n\n".self::ANSWER."\n\nSource for 4.1: [notes](https://example.com/4.1).", ChatRunDelivery::text($stored));
        self::assertSame("\n\nSource for 4.1: [notes](https://example.com/4.1).", ChatRunDelivery::rest($stored));
    }

    /** The one word inside a real addition is no sign that nothing is missing. */
    public function testAnAdditionThatNamesTheWordStays(): void
    {
        $more = 'Both releases carry a state in the changelog. For 4.1 it says that the rollout to every region has the status COMPLETE.';
        [$stored] = $this->finishing(self::ANSWER, [ScriptedChatRunModel::says($more)]);

        self::assertStringEndsWith("\n\n".$more, ChatRunDelivery::text($stored));
    }

    /** Every item was ticked too early: the model has its tools and goes on. */
    public function testAStepThatIsStillOpenIsDoneBeforeTheRunEnds(): void
    {
        [$stored, $model] = $this->finishing(self::ANSWER, [
            ScriptedChatRunModel::calls('web_search', ['query' => 'x'], 'call_x'),
            ScriptedChatRunModel::says('Release 4.0 did neither.'),
        ]);

        // Nobody asks for the complete answer again: the one above still stands.
        self::assertCount(4, $model->calls);
        self::assertCount(2, $this->tools->runs);
        self::assertContains(ChatRunFinish::GO_ON, array_column($model->calls[3]['messages'], 'content'));
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame("I look at both.\n\n".self::ANSWER."\n\nRelease 4.0 did neither.", ChatRunDelivery::text($stored));
    }

    /**
     * Only the plan again is no work: a model that does that still ends.
     *
     * @param array<string, mixed> $plan
     */
    #[TestWith([['items' => [['text' => 'Compare', 'state' => 'done']]]], 'ticked again')]
    #[TestWith([['items' => []]], 'nothing left on it')]
    #[TestWith([['items' => 'done']], 'no list')]
    public function testAPlanUpdateAloneEndsTheRun(array $plan): void
    {
        [$stored, $model] = $this->finishing(self::ANSWER, [ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, $plan)]);

        self::assertCount(3, $model->calls);
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
    }

    public function testAnItemIsOpenedAgainOnlyOnce(): void
    {
        $plan = static fn (string $state): ChatRunReply => ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => [['text' => 'Compare', 'state' => $state]]]);
        [$stored, $model] = $this->finishing(self::ANSWER, [$plan('in_progress'), $plan('done'), $plan('in_progress')]);

        self::assertCount(5, $model->calls);
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
    }

    /** The chat takes the sentences of the step list out of the answer: this one would leave the bubble empty. */
    public function testAShortAnswerBesideAnotherTickIsNoSentenceBetweenSteps(): void
    {
        $tick = ['id' => 'plan_x', 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Compare', 'state' => 'done']]]];
        [$stored] = $this->finishing('', [ScriptedChatRunModel::says('One moment.'), new ChatRunReply('It costs 42 euros.', [$tick], 1_000)]);

        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame('It costs 42 euros.', $stored->answer);
        self::assertSame(['I look at both.'], $this->sentences($stored->runId));
    }

    /** The answer came while an item was still open: the model was told to go on, and only ticked it. */
    public function testAnAnswerWrittenBeforeTheLastTickIsAskedForTheRestToo(): void
    {
        $plan = static fn (string $state): array => ['id' => 'plan_'.$state, 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Compare', 'state' => $state]]]];
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('', [$plan('in_progress'), ['id' => 'call_a', 'name' => 'web_search', 'args' => ['query' => 'a']]], 1_000),
            ScriptedChatRunModel::says(self::ANSWER),
            new ChatRunReply('The comparison is done.', [$plan('done')], 1_000),
            ScriptedChatRunModel::says(ChatRunFinish::COMPLETE),
        ));
        $state = $this->open();

        $this->drain();

        self::assertCount(4, $model->calls);
        self::assertSame(self::ANSWER."\n\nThe comparison is done.", ChatRunDelivery::text($this->stored($state->runId)));
    }

    public function testAShortSentenceIsNoAnswer(): void
    {
        [$stored, $model] = $this->finishing('', [ScriptedChatRunModel::says('I will sum this up now.'), ScriptedChatRunModel::says(self::ANSWER)]);

        self::assertSame(ChatRunFinish::REQUEST, $this->lastMessage($model, 3));
        self::assertTrue($model->listened[3], 'the answer is read as it comes');
        self::assertSame(self::ANSWER, $stored->answer);
        self::assertSame("I look at both.\n\nI will sum this up now.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
        self::assertSame('', ChatRunDelivery::rest($stored));
    }

    public function testAnEmptyReplyIsAskedForOnceMore(): void
    {
        [$stored, $model] = $this->finishing('', [ScriptedChatRunModel::says('I will sum this up now.'), ScriptedChatRunModel::says(''), ScriptedChatRunModel::says(self::ANSWER)]);

        self::assertSame(ChatRunFinish::REQUEST, $this->lastMessage($model, 4));
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame(self::ANSWER, $stored->answer);
    }

    public function testARunThatNeverGetsItsAnswerEnds(): void
    {
        [$stored, $model] = $this->finishing('', [ScriptedChatRunModel::says('I will sum this up now.'), ScriptedChatRunModel::says(''), ScriptedChatRunModel::says('')]);

        self::assertCount(5, $model->calls);
        self::assertSame(ChatRunEnd::FinishFallback, $stored->end);
        self::assertSame("I look at both.\n\nI will sum this up now.", ChatRunDelivery::text($stored));
    }

    /** Three sentences about the work are longer than an answer, and still none. */
    public function testShortSentencesDoNotAddUpToAnAnswer(): void
    {
        [$stored, $model] = $this->finishing('I have the changelog of 4.2 and the notes of 4.1, and both are compared. I mark the plan as done.', [
            ScriptedChatRunModel::says('All steps are complete, so I will now put the result together for you.'),
            ScriptedChatRunModel::says(self::ANSWER),
        ]);

        self::assertCount(4, $model->calls);
        self::assertSame(ChatRunFinish::REQUEST, $this->lastMessage($model, 3));
        self::assertSame(self::ANSWER, $stored->answer);
    }

    public function testTextBeforeTheLastSearchIsNotTheAnswer(): void
    {
        [$stored, $model] = $this->finishing('', [ScriptedChatRunModel::says('Done.'), ScriptedChatRunModel::says('The complete answer.')], withSearch: self::ANSWER);

        self::assertSame(ChatRunFinish::REQUEST, $this->lastMessage($model, 3));
        self::assertSame('The complete answer.', $stored->answer);
    }

    /** The step list shows a text that stands next to an open item, and the chat takes it out of the answer. */
    public function testALongTextNextToAnOpenItemIsNoAnswer(): void
    {
        $plan = static fn (string $compare): array => ['id' => 'plan_'.$compare, 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Search', 'state' => 'done'], ['text' => 'Compare', 'state' => $compare]]]];
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply(self::ANSWER, [$plan('in_progress')], 1_000),
            new ChatRunReply('', [$plan('done')], 1_000),
            ScriptedChatRunModel::says('Done.'),
            ScriptedChatRunModel::says('The complete answer.'),
        ));
        $state = $this->open();

        $this->drain();

        self::assertSame([self::ANSWER], $this->sentences($state->runId));
        self::assertSame(ChatRunFinish::REQUEST, $this->lastMessage($model, 3));
        self::assertSame('The complete answer.', $this->stored($state->runId)->answer);
    }

    /** One part next to a search, the other after it: the model learns which of the two the answer holds. */
    public function testTheRequestNamesWhereTheAnswerBegins(): void
    {
        $second = 'The second release, 4.1, did not touch the login at all, and nobody who runs it has to sign in again after a password reset, as the notes of that release say.';
        [$stored, $model] = $this->finishing($second, [ScriptedChatRunModel::says('Release 4.2 fixed the login.')], withSearch: self::ANSWER);

        self::assertAsksForTheRest('The second release, 4.1, did not touch the login', $this->lastMessage($model, 2));
        self::assertSame($second."\n\nRelease 4.2 fixed the login.", substr(ChatRunDelivery::text($stored), \strlen(self::ANSWER) + 2));
    }

    public function testTheAnswerStandsWhenTheModelCannotBeAsked(): void
    {
        [$stored, $model] = $this->finishing(self::ANSWER, [new ChatRunModelFailed('refused'), new ChatRunModelFailed('down')]);

        self::assertCount(4, $model->calls);
        self::assertSame(ChatRunEnd::FinishFallback, $stored->end);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
    }

    /** Media is on its way: the run waits for it before it may end. */
    public function testAnAnswerWrittenWhileMediaIsMadeIsNotAskedForTheRest(): void
    {
        $state = $this->open();
        $state->head = 1;
        $state->said = self::ANSWER;
        $state->messages[] = ['role' => 'assistant', 'content' => self::ANSWER];
        $state->plan = [['text' => 'Compare', 'state' => 'done']];
        $reply = ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => $state->plan]);
        self::assertTrue(ChatRunFinish::dueAfter($state, $reply));

        $state->media[] = ['job' => 'job-1', 'kind' => 'video', 'label' => 'The sea'];
        self::assertFalse(ChatRunFinish::dueAfter($state, $reply));
        $state->media[0]['told'] = true;
        self::assertTrue(ChatRunFinish::dueAfter($state, $reply));
        self::assertFalse(ChatRunFinish::dueAfter($state, ScriptedChatRunModel::calls('web_search', ['query' => 'x'])));
    }

    /** Making a file of the answer or sending it brings nothing new; a search does. */
    public function testTheAnswerStandsAfterAFileOrAMailButNotAfterASearch(): void
    {
        $sent = function (string $tool): ChatRunState {
            $state = $this->open();
            $state->head = 1;
            $state->messages = [
                ...$state->messages,
                ['role' => 'assistant', 'content' => self::ANSWER],
                ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => '{}']]]],
                ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => 'ok'],
                ['role' => 'assistant', 'content' => 'That is done.'],
            ];
            $state->said = self::ANSWER."\n\nThat is done.";

            return $state;
        };

        foreach (['create_document', 'export_pdf', 'add_to_knowledge', 'create_image', 'save_to_folder', 'send_mail'] as $tool) {
            self::assertSame(self::ANSWER."\n\nThat is done.", ChatRunFinish::written($sent($tool)), $tool);
        }
        self::assertNull(ChatRunFinish::written($sent('web_search')));
    }

    /** What the run writes while a film renders is answer: the step list does not take it. */
    public function testATextWrittenWhileMediaRendersIsAnswer(): void
    {
        $wait = new ChatRunReply(self::ANSWER, [['id' => 'call_w', 'name' => 'wait_for_media', 'args' => []]]);
        $state = $this->open();
        $state->head = 1;
        $state->messages[] = ['role' => 'assistant', 'content' => self::ANSWER, 'tool_calls' => [['id' => 'call_w', 'type' => 'function', 'function' => ['name' => 'wait_for_media', 'arguments' => '{}']]]];
        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'call_w', 'content' => 'The film is ready.'];
        $state->said = self::ANSWER;

        self::assertTrue(ChatRunFinish::answersWith($wait));
        self::assertSame(self::ANSWER, ChatRunFinish::written($state));
    }

    /** The person asked to keep going: what the earlier run wrote is not the answer of this one. */
    public function testWhatAnEarlierRunWroteIsNotTheAnswer(): void
    {
        $state = $this->open();
        $state->head = 1;
        $state->said = self::ANSWER;
        $state->messages[] = ['role' => 'assistant', 'content' => self::ANSWER];
        self::assertNotNull(ChatRunFinish::written($state));

        $state->messages[] = ['role' => 'user', 'content' => ChatRunContinuation::INSTRUCTION];
        $state->messages[] = ['role' => 'assistant', 'content' => 'Done.'];
        $state->said .= "\n\nDone.";

        self::assertNull(ChatRunFinish::written($state));
        self::assertSame(ChatRunFinish::REQUEST, ChatRunFinish::request($state));
    }

    /** A first reply that owed a search is no answer, and does not hide the one the run writes. */
    public function testWhatStoodBeforeTheRequestToSearchIsNotTheAnswer(): void
    {
        $state = $this->open();
        $state->head = 1;
        $state->messages[] = ['role' => 'assistant', 'content' => 'From memory: '.self::ANSWER];
        $state->messages[] = ['role' => 'user', 'content' => ChatRunAnswer::NOT_SEARCHED];
        self::assertNull(ChatRunFinish::written($state));

        $state->messages[] = ['role' => 'assistant', 'content' => self::ANSWER];
        $state->said = self::ANSWER;
        self::assertSame(self::ANSWER, ChatRunFinish::written($state));
    }

    /** What was written but never reached the person cannot stand for the answer. */
    public function testATextThePersonNeverSawIsAskedForAgain(): void
    {
        $state = $this->open();
        $state->head = 1;
        $state->messages[] = ['role' => 'assistant', 'content' => self::ANSWER];

        self::assertSame(ChatRunFinish::REQUEST, ChatRunFinish::request($state));
        self::assertNull(ChatRunFinish::answer($state, ScriptedChatRunModel::says('')));

        $state->said = 'A plan.'."\n\n".self::ANSWER;
        self::assertSame(self::ANSWER, ChatRunFinish::answer($state, ScriptedChatRunModel::says('')));
    }

    /**
     * A run with a plan of two items: a search, the tick of both items with
     * the text beside it, and what the model replies then.
     *
     * @param list<ChatRunReply|ChatRunModelFailed> $then
     *
     * @return array{0: ChatRunState, 1: ScriptedChatRunModel}
     */
    private function finishing(string $withPlanDone, array $then, string $withSearch = 'I look at both.', bool $streams = true): array
    {
        $plan = static fn (string $state): array => ['id' => 'plan_'.$state, 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Search', 'state' => $state], ['text' => 'Compare', 'state' => $state]]]];
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply($withSearch, [$plan('in_progress'), ['id' => 'call_a', 'name' => 'web_search', 'args' => ['query' => 'a']]], 1_000),
            new ChatRunReply($withPlanDone, [$plan('done')], 1_000),
            ...$then,
        ));
        $model->streams = $streams;
        $state = $this->open();

        $this->drain();

        return [$this->stored($state->runId), $model];
    }

    /** @return list<string> the sentences the step list shows */
    private function sentences(string $runId): array
    {
        return array_values(array_map(
            static fn (array $event): string => (string) $event['data']['text'],
            array_filter($this->events->replay($runId, 0), static fn (array $event): bool => ChatRunEvents::SAID === $event['event']),
        ));
    }

    private static function assertAsksForTheRest(string $beginning, mixed $message): void
    {
        self::assertIsString($message);
        self::assertStringContainsString('everything you wrote from "'.$beginning, $message);
        self::assertStringContainsString('reply with only the word '.ChatRunFinish::COMPLETE, $message);
    }

    private function lastMessage(ScriptedChatRunModel $model, int $call): mixed
    {
        $messages = $model->calls[$call]['messages'];

        return $messages[\count($messages) - 1]['content'];
    }
}
