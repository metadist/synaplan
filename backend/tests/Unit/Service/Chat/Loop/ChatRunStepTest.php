<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatLoopTools;
use App\Service\Chat\Loop\ChatRunAnswer;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunFinish;
use App\Service\Chat\Loop\ChatRunModelFailed;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunSecondTry;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStatus;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatRunUnitHandler;
use App\Service\Chat\Loop\ChatRunWrapUp;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Chat\Loop\ConnectedToolCatalog;
use App\Service\Project\ProjectTurnContext;
use PHPUnit\Framework\Attributes\TestWith;

final class ChatRunStepTest extends ChatLoopCase
{
    public function testAPlainAnswerEndsTheRunAfterOneCall(): void
    {
        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::says('Version 5.8.9 adds the Coolify guide.')));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Completed, $stored->status);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('Version 5.8.9 adds the Coolify guide.', $stored->answer);
        self::assertCount(1, $model->calls);
        self::assertSame('system', $model->calls[0]['messages'][0]['role']);
        self::assertSame('auto', $model->calls[0]['choice']);
        self::assertSame(1, $stored->steps);
        self::assertSame(1_000, $stored->costMicro);
        self::assertSame([ChatRunEvents::STEP, ChatRunEvents::ENDED], array_values(array_diff($this->eventNames($state->runId), [ChatRunEvents::TEXT])));
        self::assertSame(['completed'], $this->synced);
    }

    public function testTheAnswerIsStreamedIntoTheLogAsItIsWritten(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::says('Version 5.8.9 adds the Coolify guide and fixes the login.')));
        $state = $this->open();

        $this->drain();

        $pieces = $this->texts($state->runId);
        self::assertGreaterThan(1, \count($pieces), 'the text arrives in pieces, not at the end');
        self::assertSame('Version 5.8.9 adds the Coolify guide and fixes the login.', implode('', $pieces));
        $stored = $this->stored($state->runId);
        self::assertSame(implode('', $pieces), $stored->said);
        self::assertSame($stored->answer, ChatRunDelivery::text($stored), 'what was shown is what is stored');
        self::assertSame('', ChatRunDelivery::rest($stored));
    }

    public function testALaterStepContinuesBelowWhatTheRunAlreadySaid(): void
    {
        $this->model(new ScriptedChatRunModel(
            new ChatRunReply('Let me look.', [['id' => 'call_1', 'name' => 'web_search', 'args' => ['query' => 'x']]], 1_000),
            ScriptedChatRunModel::says('Found it.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame("Let me look.\n\nFound it.", implode('', $this->texts($state->runId)));
        self::assertSame("Let me look.\n\nFound it.", ChatRunDelivery::text($stored));
        self::assertSame('Found it.', $stored->answer);
    }

    public function testAModelThatCannotStreamStillEndsWithTheWholeAnswer(): void
    {
        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::says('Plain answer.')));
        $model->streams = false;
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame([], $this->texts($state->runId));
        self::assertSame('Plain answer.', ChatRunDelivery::text($stored));
        self::assertSame('Plain answer.', ChatRunDelivery::rest($stored), 'the stream shows it at the end');
    }

    public function testAnOpenedConnectedToolIsDeclaredFromTheNextCallOn(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ConnectedToolCatalog::NAME, ['use' => ['custom_order']]), ScriptedChatRunModel::says('Done.')));
        $state = $this->open();

        $this->drain();

        self::assertSame([[], ['custom_order']], $this->tools->openedSeen);
        self::assertSame(['custom_order'], $this->stored($state->runId)->opened);
    }

    public function testASearchRunsInTheNextUnitAndTheAnswerFollows(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'synaplan 5.8.9']),
            ScriptedChatRunModel::says('It adds the Coolify guide.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame([['name' => 'web_search', 'args' => ['query' => 'synaplan 5.8.9'], 'approvalId' => null]], $this->tools->runs);
        $tool = $model->calls[1]['messages'][3];
        self::assertSame('tool', $tool['role']);
        self::assertSame('call_1', $tool['tool_call_id']);
        self::assertSame('result of web_search', $tool['content']);
        self::assertSame(['web_search', 'custom:order', ChatLoopTools::UPDATE_PLAN, ChatRunQuestions::NAME], $model->offered(0));
    }

    /**
     * The person waits for the answer, so a step follows the one before it at
     * once, but never without a gap: in it the worker asks its other queues.
     * A failed model call is given time to pass.
     */
    public function testTheNextStepFollowsAtOnceAndAFailedCallIsTriedAgainLater(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'a']),
            new ChatRunModelFailed('529'),
            ScriptedChatRunModel::says('Done.'),
        ));
        $this->open();

        $this->drain(1);
        $gap = array_column($this->bus->queued, 'delayMs');
        $this->drain(1);
        $retry = array_column($this->bus->queued, 'delayMs');

        self::assertCount(1, $gap);
        self::assertGreaterThan(0, $gap[0]);
        self::assertLessThan(500, $gap[0]);
        self::assertSame([ChatRunUnitHandler::RETRY_GAP_MS], $retry);
    }

    public function testTheSameReadTwiceIsAnsweredFromTheTranscript(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'a', 'n' => 1], 'call_1'),
            ScriptedChatRunModel::calls('web_search', ['n' => 1, 'query' => 'a'], 'call_2'),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open();

        $this->drain();

        self::assertCount(1, $this->tools->runs);
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    /** The list says what was sent, not how the model spelled it, and the same page in another spelling is no second read. */
    public function testAStepShowsTheArgumentsItsCallWasSentWith(): void
    {
        $this->tools->sends = static fn (array $args): array => ['query' => rtrim((string) $args['query'], '/')];
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'rates///'], 'call_1'),
            ScriptedChatRunModel::calls('web_search', ['query' => 'rates/'], 'call_2'),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open();

        $this->drain();

        self::assertSame([['name' => 'web_search', 'args' => ['query' => 'rates'], 'approvalId' => null]], $this->tools->runs);
        self::assertSame([['query' => 'rates'], ['query' => 'rates']], $this->shownArgs($state->runId));
        self::assertSame('{"query":"rates///"}', $model->calls[1]['messages'][2]['tool_calls'][0]['function']['arguments'], 'the model reads its own call as it wrote it');
    }

    /** The card shows what will be sent, so the step does too, whether the person says yes or no. */
    #[TestWith([ChatRunState::DECISION_APPROVED])]
    #[TestWith([ChatRunState::DECISION_REJECTED])]
    public function testACallThatWaitedForItsCardShowsTheArgumentsOfTheCard(string $decision): void
    {
        $this->tools->sends = static fn (array $args): array => ['item' => rtrim((string) $args['item'], '/')];
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('custom:order', ['item' => 'paper///']),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open('Order paper.');
        $this->drain();
        $stored = $this->stored($state->runId);
        self::assertSame(['item' => 'paper'], $stored->pending[0]['args'], 'kept while the run waits');
        // Said once: what the card showed is not read anew.
        $this->tools->sends = static fn (array $args): array => throw new \LogicException('The person decided about this call as it was.');

        self::assertTrue($stored->decide(FakeChatRunToolbox::APPROVAL_ID, $decision));
        $stored->resume();
        $this->step->run($stored, $this->claim($stored));

        self::assertSame([['item' => 'paper']], $this->shownArgs($state->runId));
    }

    /** What the run read in the project stays in its transcript, and so does the call it made there: the run knows it to its end. */
    public function testARunRemembersTheProjectItsChatLeftWhileItWorked(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('web_search', ['query' => 'a']), ScriptedChatRunModel::says('Done.')));
        $atTheCall = null;
        $this->tools->played['web_search'] = static function (ChatRunState $state) use (&$atTheCall): ChatToolResult {
            $atTheCall = $state->filesFirst;

            return ChatToolResult::text('Three links.');
        };
        $this->world->now = $this->scope(new ProjectTurnContext('grp_p1', 'Kitchen', null));
        $state = $this->open();

        $this->drain(1);
        self::assertTrue($this->stored($state->runId)->filesFirst, 'stored with the call the model made');
        $this->world->now = $this->scope();
        $this->drain();

        self::assertTrue($atTheCall);
        self::assertTrue($this->stored($state->runId)->filesFirst);
    }

    public function testARunThatWorkedInNoProjectDoesNotSayItDid(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::says('Done.')));
        $state = $this->open();

        $this->drain();

        self::assertFalse($this->stored($state->runId)->filesFirst);
    }

    /** From the transcript it would come back as a read that worked: the step list would say so, and the count of failures in a row would start again. */
    public function testTheSameReadThatFailedRunsAgainAndIsShownAsFailedAgain(): void
    {
        $this->tools->fails = ['web_search'];
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'a'], 'call_1'),
            ScriptedChatRunModel::calls('web_search', ['query' => 'a'], 'call_2'),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open();

        $this->drain();

        self::assertCount(2, $this->tools->runs);
        self::assertSame([true, true], array_column($this->shownSteps($state->runId), 'failed'));
        self::assertSame([], $this->stored($state->runId)->reads);
    }

    /** A no is nothing that was read: from the transcript it would come back as a read that worked. The person is asked again, as for an action. */
    public function testTheSameReadThatThePersonDeclinedWaitsForACardOfItsOwn(): void
    {
        $this->tools->played['web_search'] = static fn (): ChatToolResult => ChatToolResult::waitsFor(FakeChatRunToolbox::APPROVAL_ID);
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'a'], 'call_1'),
            ScriptedChatRunModel::calls('web_search', ['query' => 'a'], 'call_2'),
        ));
        $state = $this->open();
        $this->drain();
        $stored = $this->stored($state->runId);
        self::assertTrue($stored->decide(FakeChatRunToolbox::APPROVAL_ID, ChatRunState::DECISION_REJECTED));
        $stored->resume();

        $claim = $this->claim($stored);
        self::assertSame(ChatRunStep::UNIT, $this->step->run($stored, $claim), 'the model reads the no and asks for the same again');
        self::assertNull($this->step->run($stored, $claim));

        self::assertSame(ChatRunState::WAIT_APPROVAL, $stored->waitReason);
        self::assertSame(FakeChatRunToolbox::APPROVAL_ID, $stored->awaitedApproval());
        self::assertCount(2, $this->tools->runs);
        self::assertSame([], $stored->reads);
        self::assertSame([true], array_column($this->shownSteps($state->runId), 'declined'), 'the list shows the no, and no search that worked');
    }

    public function testAWriteWaitsForItsApprovalAndIsNeverRunWithoutIt(): void
    {
        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order', ['item' => 'paper'])));
        $state = $this->open('Order paper.');

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Waiting, $stored->status);
        self::assertSame(ChatRunState::WAIT_APPROVAL, $stored->waitReason);
        self::assertSame(FakeChatRunToolbox::APPROVAL_ID, $stored->awaitedApproval());
        self::assertSame([], $this->bus->queued);
        self::assertCount(1, $model->calls);
        self::assertSame([['name' => 'custom:order', 'args' => ['item' => 'paper'], 'approvalId' => null]], $this->tools->runs);
        self::assertContains(ChatRunEvents::WAITING, $this->eventNames($state->runId));
        self::assertSame(['running', 'waiting_for_you'], $this->synced);

        // A redelivered unit does not run the write or call the model again.
        $this->bus->dispatch($state->runId, ChatRunStep::UNIT, $stored->expectedSeq(), 0);
        $this->drain();
        self::assertCount(1, $this->tools->runs);
        self::assertCount(1, $model->calls);
    }

    public function testAStoredRunWaitingForApprovalNeverRunsTheWriteOnItsOwn(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->open();
        $this->drain();
        $stored = $this->stored($state->runId);

        // Even when a unit is forced through, an undecided approval keeps the run waiting.
        $stored->resume();
        self::assertNull($this->step->run($stored, $this->claim($stored)));
        self::assertSame(ChatRunStatus::Waiting, $stored->status);
        self::assertCount(1, $this->tools->runs);
    }

    public function testAnApprovedWriteIsNamedAgainWhileItRunsSoTheListShowsWhatRuns(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('custom:order', ['item' => 'paper']),
            ScriptedChatRunModel::says('Ordered.'),
        ));
        $state = $this->open('Order paper.');
        $this->drain();
        $stored = $this->stored($state->runId);

        self::assertTrue($stored->decide(FakeChatRunToolbox::APPROVAL_ID, ChatRunState::DECISION_APPROVED));
        $stored->resume();
        $this->step->run($stored, $this->claim($stored));

        $names = $this->eventNames($state->runId);
        $waited = array_search(ChatRunEvents::WAITING, $names, true);
        self::assertIsInt($waited);
        $after = \array_slice($names, $waited + 1);
        self::assertContains(ChatRunEvents::TOOL_CALL, $after);
        self::assertLessThan(array_search(ChatRunEvents::TOOL_RESULT, $after, true), array_search(ChatRunEvents::TOOL_CALL, $after, true));
        self::assertCount(2, $this->tools->runs);
    }

    public function testAMovedOutChatNoLongerOffersTheProjectSources(): void
    {
        $this->world->now = $this->scope(new ProjectTurnContext('project-key', 'Launch', 'Answer in short sentences.'));
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'x']),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open();
        $unit = new \App\Service\Run\RunUnit($this->store->runs(), $this->handler, $this->bus);
        $first = array_shift($this->bus->queued);
        $unit->handle($first['runId'], $first['unit'], $first['seq']);

        self::assertContains('knowledge_search', $model->offered(0));
        self::assertStringContainsString('Answer in short sentences.', (string) $model->calls[0]['messages'][0]['content']);

        $this->world->now = $this->scope();
        $this->drain();

        self::assertNotContains('knowledge_search', $model->offered(1));
        self::assertStringNotContainsString('Answer in short sentences.', (string) $model->calls[1]['messages'][0]['content']);
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    /**
     * @return iterable<string, array{ChatRunEnd, ChatRunStatus}>
     */
    public static function closedWorlds(): iterable
    {
        yield 'account deleted or suspended' => [ChatRunEnd::AccountGone, ChatRunStatus::Interrupted];
        yield 'chat deleted or not the owner\'s' => [ChatRunEnd::ChatGone, ChatRunStatus::Interrupted];
        yield 'loop switched off' => [ChatRunEnd::LoopOff, ChatRunStatus::Stopped];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('closedWorlds')]
    public function testARunWhoseWorldClosedEndsBeforeAnyCall(ChatRunEnd $end, ChatRunStatus $status): void
    {
        $this->world->now = $end;
        $model = $this->model(new ScriptedChatRunModel());
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame($status, $stored->status);
        self::assertSame($end, $stored->end);
        self::assertSame([], $model->calls);
        self::assertSame([], $this->tools->runs);
    }

    public function testAnEmptyBudgetEndsWithoutAnotherPaidCall(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'x']),
            ScriptedChatRunModel::says('Never asked for.'),
        ));
        $state = $this->open();
        $unit = new \App\Service\Run\RunUnit($this->store->runs(), $this->handler, $this->bus);
        $first = array_shift($this->bus->queued);
        $unit->handle($first['runId'], $first['unit'], $first['seq']);

        $this->budget->left = false;
        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::BudgetUsed, $stored->status);
        self::assertSame(ChatRunEnd::BudgetUsed, $stored->end);
        self::assertCount(1, $model->calls);
        self::assertNull($stored->wrapUp);
        self::assertSame(2, $this->budget->checks);
    }

    public function testABudgetNearlyUsedUpEndsWithOneWrapUpCall(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'x']),
            ScriptedChatRunModel::says('What I found so far.'),
        ));
        $state = $this->open();
        $unit = new \App\Service\Run\RunUnit($this->store->runs(), $this->handler, $this->bus);
        $first = array_shift($this->bus->queued);
        $unit->handle($first['runId'], $first['unit'], $first['seq']);

        // Allowed, but nothing is left beyond the reserve of the wrap-up call.
        $this->budget->leftMicro = 0;
        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::BudgetUsed, $stored->status);
        self::assertSame(ChatRunEnd::PayerEmpty, $stored->end);
        self::assertCount(2, $model->calls);
        self::assertSame([], $model->calls[1]['tools']);
        self::assertSame(ChatRunWrapUp::opening(ChatRunEnd::PayerEmpty, 'de')."\n\nWhat I found so far.", $stored->answer);
    }

    public function testInAChatOfSeveralPeopleTheWrapUpNamesNoBudget(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'x']),
            ScriptedChatRunModel::says('What I found so far.'),
        ));
        $state = $this->open(shared: true);
        $unit = new \App\Service\Run\RunUnit($this->store->runs(), $this->handler, $this->bus);
        $first = array_shift($this->bus->queued);
        $unit->handle($first['runId'], $first['unit'], $first['seq']);
        $this->budget->leftMicro = 0;
        $this->drain();

        self::assertSame("Ein Nutzungslimit ist fast erreicht. Hier ist, was ich bisher habe.\n\nWhat I found so far.", $this->stored($state->runId)->answer);
        self::assertStringNotContainsString('monthly budget', (string) json_encode($model->calls[1]['messages']));
    }

    public function testAStopEndsTheRunWithoutAnotherCall(): void
    {
        $model = $this->model(new ScriptedChatRunModel());
        $state = $this->open();
        $this->store->runs()->requestCancel($state->runId);

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Stopped, $stored->status);
        self::assertSame(ChatRunEnd::StoppedByUser, $stored->end);
        self::assertSame([], $model->calls);
    }

    /** Other tools or a forced choice would have the provider read the whole transcript again at the full price. */
    public function testAfterAWorkedOffPlanTheAnswerIsAskedForWithTheSameToolsAsBefore(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => [['text' => 'Search', 'state' => 'in_progress'], ['text' => 'Compare', 'state' => 'pending']]]),
            ScriptedChatRunModel::says('Searching now.'),
            ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => [['text' => 'Search', 'state' => 'done'], ['text' => 'Compare', 'state' => 'done']]]),
            ScriptedChatRunModel::says('All done.'),
            ScriptedChatRunModel::says('Here is the comparison.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame('Here is the comparison.', $stored->answer);
        self::assertSame($model->calls[3]['tools'], $model->calls[4]['tools']);
        self::assertSame($model->calls[3]['choice'], $model->calls[4]['choice']);
        self::assertSame($model->calls[4]['messages'], [...$model->calls[3]['messages'], ...\array_slice($model->calls[4]['messages'], \count($model->calls[3]['messages']))]);
        // Several Claude models refuse a call that ends on the model's own words.
        self::assertSame(['role' => 'user', 'content' => ChatRunFinish::REQUEST], $model->calls[4]['messages'][\count($model->calls[4]['messages']) - 1]);
        self::assertNotContains(ChatRunFinish::REQUEST, array_column($stored->messages, 'content'));
        self::assertContains(ChatRunEvents::PLAN, $this->eventNames($state->runId));
        self::assertTrue($model->listened[4]);
        self::assertSame("Searching now.\n\nAll done.\n\nHere is the comparison.", ChatRunDelivery::text($stored));
        self::assertSame('', ChatRunDelivery::rest($stored));
    }

    public function testWhenTheAnswerCannotBeAskedForTheLastTextStands(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => [['text' => 'Search', 'state' => 'done']]]),
            ScriptedChatRunModel::says('The short answer is yes.'),
            new ChatRunModelFailed('refused'),
            ScriptedChatRunModel::says(''),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::FinishFallback, $stored->end);
        self::assertSame(ChatRunStatus::Completed, $stored->status);
        self::assertSame('The short answer is yes.', $stored->answer);
    }

    public function testAModelThatNeverMovesThePlanGetsOneFreshStartThenEnds(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => [['text' => 'Search', 'state' => 'pending']]]),
            ...array_fill(0, 10, ScriptedChatRunModel::says('Thinking.')),
        ));
        $state = $this->open();

        $this->drain(40);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::NoProgress, $stored->end);
        self::assertSame(11, $stored->steps);
        self::assertTrue($stored->retried);
        self::assertSame(1, \count(array_keys(array_column($stored->messages, 'content'), ChatRunSecondTry::NO_PROGRESS, true)));
    }

    public function testAfterItsFreshStartAModelThatWorksAgainFinishes(): void
    {
        $this->model(new ScriptedChatRunModel(...[
            ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => [['text' => 'Search', 'state' => 'pending']]]),
            ...array_fill(0, 5, ScriptedChatRunModel::says('Thinking.')),
            ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => [['text' => 'Search', 'state' => 'done']]]),
            ScriptedChatRunModel::says('All done.'),
            ScriptedChatRunModel::says('The login was fixed.'),
        ]));
        $state = $this->open();

        $this->drain(40);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Finished, $stored->end);
        self::assertSame('The login was fixed.', $stored->answer);
    }

    public function testAFailedCallIsTriedOnceMoreWithoutRunningTheToolsAgain(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'release']),
            new ChatRunModelFailed('provider down'),
            ScriptedChatRunModel::says('It adds the guide.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame(0, $stored->modelFailures);
        self::assertCount(1, $this->tools->runs);
        self::assertCount(3, $model->calls);
        self::assertSame('result of web_search', $model->calls[2]['messages'][3]['content']);
    }

    public function testTwoFailedCallsInARowEndTheRunWithTheReason(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('provider down'), new ChatRunModelFailed('provider down')));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Failed, $stored->status);
        self::assertSame(ChatRunEnd::ModelFailed, $stored->end);
        self::assertNull($stored->answer);
        self::assertFalse($this->store->runs()->isClaimed($state->runId, $stored->expectedSeq()));
        self::assertStringContainsString('KI-Modell', ChatRunDelivery::text($stored));
        self::assertSame('failed', end($this->synced));
    }

    public function testAnEmptyReplyIsNoAnswerAndTheModelIsToldOnce(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'release']),
            new ChatRunReply(''),
            ScriptedChatRunModel::says('It adds the guide.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('It adds the guide.', $stored->answer);
        self::assertSame(0, $stored->modelFailures);
        self::assertCount(1, $this->tools->runs);
        self::assertCount(3, $model->calls);
        $last = end($model->calls[2]['messages']);
        self::assertSame(ChatRunAnswer::EMPTY_REPLY, $last['content']);
    }

    public function testAnEmptyReplyAfterToolResultsIsNoAnswerEvenWhenTheRunSpokeBefore(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('Let me look that up.', [['id' => 'call_1', 'name' => 'web_search', 'args' => ['query' => 'release']]], 1_000),
            new ChatRunReply(''),
            ScriptedChatRunModel::says('It adds the guide.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('It adds the guide.', $stored->answer);
        self::assertCount(3, $model->calls);
        $last = end($model->calls[2]['messages']);
        self::assertSame(ChatRunAnswer::EMPTY_REPLY, $last['content']);
    }

    public function testAReplyOfOnlyReasoningCountsAsEmpty(): void
    {
        $this->model(new ScriptedChatRunModel(
            new ChatRunReply('<think>What now?</think>'),
            ScriptedChatRunModel::says('Here it is.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('Here it is.', $stored->answer);
    }

    public function testAnAnswerAfterReasoningIsStoredOnceWithoutTheReasoning(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunReply("<think>Which year?</think>\n\nIt was 2024.")));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('It was 2024.', $stored->answer);
        self::assertSame(1, substr_count(ChatRunDelivery::text($stored), 'It was 2024.'));
        self::assertStringNotContainsString('Which year?', ChatRunDelivery::text($stored));
    }

    public function testTwoEmptyRepliesInARowEndTheRunWithTheTrueReason(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunReply(''), new ChatRunReply('  ')));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Failed, $stored->status);
        self::assertSame(ChatRunEnd::ModelFailed, $stored->end);
        self::assertStringContainsString('KI-Modell', ChatRunDelivery::text($stored));
    }

    public function testAFailedCallThenAnEmptyReplyEndTheRunToo(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('provider down'), new ChatRunReply('')));
        $state = $this->open();

        $this->drain();

        self::assertSame(ChatRunEnd::ModelFailed, $this->stored($state->runId)->end);
    }

    public function testToolCallsBeyondTheStepLimitAreSkipped(): void
    {
        $calls = [];
        $limit = \App\Service\Tool\Execution\ToolLimits::MAX_TOOLS_PER_TURN;
        for ($i = 0; $i < $limit + 2; ++$i) {
            $calls[] = ['id' => 'c'.$i, 'name' => 'web_search', 'args' => ['query' => 'q'.$i]];
        }
        $this->model(new ScriptedChatRunModel(new ChatRunReply('', $calls), ScriptedChatRunModel::says('Done.')));
        $state = $this->open();

        $this->drain();

        self::assertCount($limit, $this->tools->runs);
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    private function claim(ChatRunState $state): \App\Service\Run\RunClaim
    {
        $token = $this->store->runs()->claim($state->runId, $state->expectedSeq(), 60_000);
        self::assertNotNull($token);

        return new \App\Service\Run\RunClaim($this->store->runs(), $state->runId, $state->expectedSeq(), $token, 60_000);
    }

    /** @return list<mixed> the arguments the step list shows, call by call */
    private function shownArgs(string $runId): array
    {
        return array_map(static fn (array $step): mixed => json_decode((string) $step['args'], true, flags: \JSON_THROW_ON_ERROR), $this->shownSteps($runId));
    }

    /** @return list<array<string, mixed>> what the step list keeps of each call that ended */
    private function shownSteps(string $runId): array
    {
        $results = array_filter($this->events->replay($runId, 0), static fn (array $record): bool => ChatRunEvents::TOOL_RESULT === $record['event']);

        return array_column($results, 'data');
    }

    /** @return list<string> the text pieces the run's log carries */
    private function texts(string $runId): array
    {
        $texts = [];
        foreach ($this->events->replay($runId, 0) as $record) {
            if (ChatRunEvents::TEXT === $record['event']) {
                $texts[] = (string) $record['data']['text'];
            }
        }

        return $texts;
    }
}
