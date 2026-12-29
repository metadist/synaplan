<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatLoopTools;
use App\Service\Chat\Loop\ChatRunContinuation;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunFinish;
use App\Service\Chat\Loop\ChatRunModelFailed;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunState;

/**
 * A run that worked off its plan ends in a finish call. The person read what
 * the model wrote before it: the answer stands in the chat once, and never
 * goes missing.
 */
final class ChatRunFinishTest extends ChatLoopCase
{
    private const ANSWER = 'Release 4.2 fixed the login for everyone and changed how sessions expire after a password reset. Release 4.1 did neither ([changelog](https://example.com/changelog)).';

    public function testAnAnswerAlreadyWrittenStandsOnceWhenFinishHasNothingToAdd(): void
    {
        [$stored, $model] = $this->finishing([ScriptedChatRunModel::says(self::ANSWER)], $this->finish(''));

        self::assertAsksForTheRest('Release 4.2 fixed the login', $this->lastMessage($model, 3));
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame(self::ANSWER, $stored->answer);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
        self::assertSame('', ChatRunDelivery::rest($stored));
        self::assertCount(4, $model->calls);
    }

    public function testWhatFinishAddsStandsBelowTheAnswer(): void
    {
        [$stored, $model] = $this->finishing([ScriptedChatRunModel::says(self::ANSWER)], $this->finish('Source for 4.1: [notes](https://example.com/4.1).'));

        self::assertAsksForTheRest('Release 4.2 fixed the login', $this->lastMessage($model, 3));
        self::assertSame("I look at both.\n\n".self::ANSWER."\n\nSource for 4.1: [notes](https://example.com/4.1).", ChatRunDelivery::text($stored));
        self::assertSame("\n\nSource for 4.1: [notes](https://example.com/4.1).", ChatRunDelivery::rest($stored));
    }

    /** Asked freely once more, models wrote the answer a second time. */
    public function testAnAnswerWrittenWithTheLastPlanUpdateGoesStraightToFinish(): void
    {
        [$stored, $model] = $this->finishing([], $this->finish(''), self::ANSWER);

        self::assertCount(3, $model->calls);
        self::assertSame([ChatLoopTools::FINISH], $model->offered(2));
        self::assertAsksForTheRest('Release 4.2 fixed the login', $this->lastMessage($model, 2));
        self::assertSame(self::ANSWER, $stored->answer);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
        // The chat takes the sentences of the step list out of the answer: there the bubble would be empty.
        self::assertSame(['I look at both.'], $this->sentences($stored->runId));
    }

    /** Media is on its way: the run waits for it before it may end. */
    public function testAnAnswerWrittenWhileMediaIsMadeDoesNotGoToFinish(): void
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

    /** Every item was ticked too early: the model gets its tools back, once. */
    public function testAFinishThatSaysWorkIsOpenGivesTheToolsBackOnce(): void
    {
        $partial = ScriptedChatRunModel::calls(ChatLoopTools::FINISH, ['result' => '', 'outcome' => 'partial']);
        $plan = ['items' => [['text' => 'Compare', 'state' => 'done']]];
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply(self::ANSWER, [['id' => 'plan_1', 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => $plan]], 1_000),
            $partial,
            ScriptedChatRunModel::calls('web_search', ['query' => 'x'], 'call_x'),
            new ChatRunReply(self::ANSWER.' And one more.', [['id' => 'plan_2', 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => $plan]], 1_000),
            $partial,
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunFinish::GO_ON, $this->lastMessage($model, 2));
        self::assertContains('web_search', $model->offered(2));
        self::assertCount(5, $model->calls);
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame(self::ANSWER.' And one more.', $stored->answer);
    }

    /** The answer came while an item was still open: the model was told to go on, and only ticked it. */
    public function testAnAnswerWrittenBeforeTheLastTickGoesStraightToFinishToo(): void
    {
        $plan = static fn (string $state): array => ['id' => 'plan_'.$state, 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Compare', 'state' => $state]]]];
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('', [$plan('in_progress'), ['id' => 'call_a', 'name' => 'web_search', 'args' => ['query' => 'a']]], 1_000),
            ScriptedChatRunModel::says(self::ANSWER),
            new ChatRunReply('The comparison is done.', [$plan('done')], 1_000),
            $this->finish(''),
        ));
        $state = $this->open();

        $this->drain();

        self::assertCount(4, $model->calls);
        self::assertSame(self::ANSWER."\n\nThe comparison is done.", ChatRunDelivery::text($this->stored($state->runId)));
    }

    public function testAShortSentenceBeforeFinishIsNoAnswer(): void
    {
        [$stored, $model] = $this->finishing([ScriptedChatRunModel::says('I will sum this up now.')], $this->finish(self::ANSWER));

        self::assertSame(ChatRunFinish::REQUEST, $this->lastMessage($model, 3));
        self::assertSame(self::ANSWER, $stored->answer);
        self::assertSame("I look at both.\n\nI will sum this up now.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
    }

    public function testAnEmptyFinishAfterAShortSentenceIsAskedForOnceMore(): void
    {
        [$stored, $model] = $this->finishing(
            [ScriptedChatRunModel::says('I will sum this up now.')],
            $this->finish(''),
            '',
            new ChatRunReply((string) json_encode(['result' => self::ANSWER, 'outcome' => 'done'])),
        );

        self::assertSame(ChatRunFinish::JSON_REQUEST, $this->lastMessage($model, 4));
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame(self::ANSWER, $stored->answer);
    }

    /** Three sentences about the work are longer than an answer, and still none. */
    public function testShortSentencesDoNotAddUpToAnAnswer(): void
    {
        [$stored, $model] = $this->finishing(
            [ScriptedChatRunModel::says('All steps are complete, so I will now put the result together for you.')],
            $this->finish(self::ANSWER),
            'I have the changelog of 4.2 and the notes of 4.1, and both are compared. I mark the plan as done.',
        );

        self::assertCount(4, $model->calls);
        self::assertSame(ChatRunFinish::REQUEST, $this->lastMessage($model, 3));
        self::assertSame(self::ANSWER, $stored->answer);
    }

    public function testTextBeforeTheLastSearchIsNotTheAnswer(): void
    {
        [$stored, $model] = $this->finishing([ScriptedChatRunModel::says('Done.')], $this->finish('The complete answer.'), '', null, self::ANSWER);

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
            $this->finish('The complete answer.'),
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
        [$stored, $model] = $this->finishing([ScriptedChatRunModel::says($second)], $this->finish('Release 4.2 fixed the login.'), '', null, self::ANSWER);

        self::assertAsksForTheRest('The second release, 4.1, did not touch the login', $this->lastMessage($model, 3));
        self::assertSame($second."\n\nRelease 4.2 fixed the login.", substr(ChatRunDelivery::text($stored), \strlen(self::ANSWER) + 2));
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

    /** A model that takes no required tool call is asked for JSON, with the same choice. */
    public function testTheJsonFallbackMayLeaveTheResultEmptyToo(): void
    {
        [$stored, $model] = $this->finishing(
            [ScriptedChatRunModel::says(self::ANSWER)],
            new ChatRunModelFailed('tool_choice required is not supported'),
            '',
            new ChatRunReply('{"result": "", "outcome": "done"}'),
        );

        self::assertAsksForTheRest('Release 4.2 fixed the login', $this->lastMessage($model, 4), 'Reply with only a JSON object');
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
    }

    /** "Nothing is missing" in words, instead of the JSON, is nothing for the person. */
    public function testProseInsteadOfTheJsonIsNotShownBelowTheAnswer(): void
    {
        [$stored] = $this->finishing(
            [ScriptedChatRunModel::says(self::ANSWER)],
            new ChatRunModelFailed('tool_choice required is not supported'),
            '',
            new ChatRunReply('The text above already answers the question.'),
        );

        self::assertSame(ChatRunEnd::FinishFallback, $stored->end);
        self::assertSame("I look at both.\n\n".self::ANSWER, ChatRunDelivery::text($stored));
    }

    public function testTheAnswerStandsWhenBothFinishCallsFail(): void
    {
        $plan = static fn (string $state): array => ['id' => 'plan_'.$state, 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Compare', 'state' => $state]]]];
        $this->model(new ScriptedChatRunModel(
            new ChatRunReply('', [$plan('in_progress'), ['id' => 'call_a', 'name' => 'web_search', 'args' => ['query' => 'a']]], 1_000),
            ScriptedChatRunModel::says(self::ANSWER),
            new ChatRunReply('The comparison is done.', [$plan('done')], 1_000),
            new ChatRunModelFailed('refused'),
            new ChatRunModelFailed('down'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::FinishFallback, $stored->end);
        self::assertSame(self::ANSWER."\n\nThe comparison is done.", $stored->answer);
        self::assertSame($stored->answer, ChatRunDelivery::text($stored));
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

    /** What was written but never reached the person cannot stand for the answer. */
    public function testATextThePersonNeverSawIsAskedForAgain(): void
    {
        $state = $this->open();
        $state->head = 1;
        $state->messages[] = ['role' => 'assistant', 'content' => self::ANSWER];

        self::assertSame(ChatRunFinish::REQUEST, ChatRunFinish::request($state));
        self::assertNull(ChatRunFinish::answer($state, ['result' => '', 'outcome' => 'done']));
        self::assertNull(ChatRunFinish::answer($state, ['outcome' => 'done']));

        $state->said = 'A plan.'."\n\n".self::ANSWER;
        self::assertSame(self::ANSWER, ChatRunFinish::answer($state, ['result' => ' ', 'outcome' => 'done']));
        self::assertNull(ChatRunFinish::answer($state, ['outcome' => 'done']), 'a call without a result is broken, not empty');
    }

    /**
     * A run with a plan of two items: a search, the plan done, what the model
     * says then, and the finish call.
     *
     * @param list<ChatRunReply> $says
     *
     * @return array{0: ChatRunState, 1: ScriptedChatRunModel}
     */
    private function finishing(array $says, ChatRunReply|ChatRunModelFailed $finish, string $withPlanDone = '', ChatRunReply|ChatRunModelFailed|null $json = null, string $withSearch = 'I look at both.'): array
    {
        $plan = static fn (string $state): array => ['id' => 'plan_'.$state, 'name' => ChatLoopTools::UPDATE_PLAN, 'args' => ['items' => [['text' => 'Search', 'state' => $state], ['text' => 'Compare', 'state' => $state]]]];
        $script = [
            new ChatRunReply($withSearch, [$plan('in_progress'), ['id' => 'call_a', 'name' => 'web_search', 'args' => ['query' => 'a']]], 1_000),
            new ChatRunReply($withPlanDone, [$plan('done')], 1_000),
            ...$says,
            $finish,
        ];
        $model = $this->model(new ScriptedChatRunModel(...[...$script, ...(null === $json ? [] : [$json])]));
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

    private function finish(string $result): ChatRunReply
    {
        return ScriptedChatRunModel::calls(ChatLoopTools::FINISH, ['result' => $result, 'outcome' => 'done']);
    }

    private static function assertAsksForTheRest(string $beginning, mixed $message, string $form = 'Call finish now.'): void
    {
        self::assertIsString($message);
        self::assertStringContainsString($form, $message);
        self::assertStringContainsString('everything you wrote from "'.$beginning, $message);
        self::assertStringContainsString('when nothing is missing', $message);
    }

    private function lastMessage(ScriptedChatRunModel $model, int $call): mixed
    {
        $messages = $model->calls[$call]['messages'];

        return $messages[\count($messages) - 1]['content'];
    }
}
