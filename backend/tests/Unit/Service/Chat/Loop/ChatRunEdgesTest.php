<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Exception\ProviderException;
use App\AI\Service\AiFacade;
use App\AI\Tool\TextToolProtocol;
use App\AI\ToolCalling\ToolCallParser;
use App\Entity\Run;
use App\Repository\ConfigRepository;
use App\Repository\RunRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatLoopConfig;
use App\Service\Chat\Loop\ChatLoopModels;
use App\Service\Chat\Loop\ChatLoopOff;
use App\Service\Chat\Loop\ChatLoopTools;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunModelFailed;
use App\Service\Chat\Loop\ChatRunNumberedSources;
use App\Service\Chat\Loop\ChatRunPrompt;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunRequest;
use App\Service\Chat\Loop\ChatRunStarter;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Loop\FacadeChatRunModel;
use App\Service\Chat\Loop\MessengerChatRunUnitBus;
use App\Service\ModelConfigService;
use App\Tests\Support\ChatOfOnePerson;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class ChatRunEdgesTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';

    public function testTheModelCallIsBilledOnTheTurnsModelAndItsToolCallsAreRead(): void
    {
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::once())->method('chat')
            ->with(self::anything(), 7, self::callback(static fn (array $o): bool => 'anthropic' === $o['provider'] && 'claude-sonnet-5-5' === $o['model']
                && 'chat-run-'.self::RUN_ID === $o['usage_turn_id'] && 'auto' === $o['tool_choice'] && 1 === \count($o['tools'])))
            ->willReturn([
                'content' => 'Looking.',
                'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'web_search', 'arguments' => '{"query":"x"}'], 'thought_signature' => 'sig']],
                'facade_charged_cost' => '0.004200',
            ]);

        $reply = $this->model($ai, true)->call($this->state('anthropic'), [], [['type' => 'function', 'function' => ['name' => 'web_search']]], 'auto');

        self::assertSame('Looking.', $reply->content);
        self::assertSame('web_search', $reply->toolCalls[0]['name']);
        self::assertSame(['query' => 'x'], $reply->toolCalls[0]['args']);
        self::assertSame(4_200, $reply->costMicro);
    }

    public function testAModelWithoutToolCallsGetsTheToolsAsTextOnAStreamedCall(): void
    {
        $ai = $this->createMock(AiFacade::class);
        // Only the streamed call reads the text protocol, listener or not.
        $ai->expects(self::never())->method('chat');
        $ai->expects(self::once())->method('chatStream')
            ->with(self::anything(), self::isCallable(), 7, self::callback(static fn (array $o): bool => true === $o[TextToolProtocol::OPTION] && 'required' === $o['tool_choice'] && 1 === \count($o['tools'])))
            ->willReturnCallback(static function (array $messages, callable $chunk): array {
                $chunk('Looking.');

                return ['content' => 'Looking.', 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'web_search', 'arguments' => '{"query":"x"}']]]];
            });

        $reply = $this->model($ai, false)->call($this->state('ollama'), [], [['type' => 'function', 'function' => ['name' => 'web_search']]], 'required');

        self::assertSame('Looking.', $reply->content);
        self::assertSame([['id' => 'call_1', 'name' => 'web_search', 'args' => ['query' => 'x']]], $reply->toolCalls);
    }

    public function testAModelWithToolCallsIsNotAskedForTheTextProtocol(): void
    {
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::once())->method('chat')
            ->with(self::anything(), 7, self::callback(static fn (array $o): bool => !isset($o[TextToolProtocol::OPTION]) && 1 === \count($o['tools'])))
            ->willReturn(['content' => 'Plain answer.']);

        $this->model($ai, true)->call($this->state('anthropic'), [], [['type' => 'function', 'function' => ['name' => 'web_search']]], 'auto');
    }

    public function testClaudeReadsThePagesAsSearchResultsAndOtherModelsAsText(): void
    {
        $page = "Title: Report\nURL: https://example.org/report\n\nRevenue rose 12%.";
        $messages = [
            ['role' => 'user', 'content' => 'Revenue?'],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_fetch', 'content' => $page],
        ];
        $sent = [];
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('chat')
            ->willReturnCallback(static function (array $m) use (&$sent): array {
                $sent[] = $m[1]['content'];

                return ['content' => 'ok'];
            });

        $web = [['type' => 'function', 'function' => ['name' => 'web_fetch']]];
        $this->model($ai, true)->call($this->state('anthropic'), $messages, $web, 'auto');
        $this->model($ai, true)->call($this->state('openai'), $messages, $web, 'auto');

        self::assertSame('search_result', $sent[0][0]['type'] ?? null);
        self::assertSame('https://example.org/report', $sent[0][0]['source']);
        self::assertSame("Source [1]\n".$page, $sent[1], 'another model reads the page as text, numbered');
    }

    public function testAnotherModelsSourceNumbersBecomeLinksInTheStreamAndTheReply(): void
    {
        $messages = [
            ['role' => 'system', 'content' => 'Rules.'],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_fetch', 'content' => "Title: Report\nURL: https://example.org/report\n\nRevenue rose 12%."],
        ];
        $sent = [];
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::once())->method('chatStream')
            ->willReturnCallback(static function (array $m, callable $chunk) use (&$sent): array {
                $sent = $m;
                $chunk('Revenue rose 12% [');
                $chunk('1] and [7].');

                return ['content' => 'Revenue rose 12% [1] and [7].'];
            });
        $heard = '';

        $reply = $this->model($ai, true)->call($this->state('openai'), $messages, [['type' => 'function', 'function' => ['name' => 'web_fetch']]], 'auto', static function (string $text) use (&$heard): void {
            $heard .= $text;
        });

        $linked = 'Revenue rose 12% [example.org](https://example.org/report) and.';
        self::assertSame($linked, $reply->content);
        self::assertSame($linked, $heard, 'the stream shows what the reply keeps');
        self::assertStringEndsWith(ChatRunNumberedSources::NOTE, $sent[0]['content']);
    }

    public function testAFinishCallOfAnotherModelGetsTheNoteOnlyOnceItHoldsPages(): void
    {
        $rules = ['role' => 'system', 'content' => 'Rules.'];
        $page = ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_fetch', 'content' => "Title: Report\nURL: https://example.org/report\n\nRevenue rose 12%."];
        $sent = [];
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('chat')
            ->willReturnCallback(static function (array $m) use (&$sent): array {
                $sent[] = $m[0]['content'];

                return ['content' => 'ok'];
            });

        $this->model($ai, true)->call($this->state('openai'), [$rules, ['role' => 'user', 'content' => 'Hi']], [ChatLoopTools::finish()], 'required');
        $this->model($ai, true)->call($this->state('openai'), [$rules, $page], [ChatLoopTools::finish()], 'required');

        self::assertSame(['Rules.', "Rules.\n\n".ChatRunNumberedSources::NOTE], $sent);
    }

    public function testAClaudeCallWithoutTheWebToolsReadsThePagesAsTextAndGetsNoCitationNote(): void
    {
        $page = "Title: Report\nURL: https://example.org/report\n\nRevenue rose 12%.";
        $messages = [
            ['role' => 'system', 'content' => 'Rules.'],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_fetch', 'content' => $page],
        ];
        $sent = [];
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('chat')
            ->willReturnCallback(static function (array $m) use (&$sent): array {
                $sent[] = $m;

                return ['content' => 'ok'];
            });

        // The finish call answers in a tool argument; a compaction or a JSON answer offers no tools.
        $this->model($ai, true)->call($this->state('anthropic'), $messages, [ChatLoopTools::finish()], 'required');
        $this->model($ai, true)->call($this->state('anthropic'), $messages, [], null);

        foreach ($sent as $call) {
            self::assertSame($messages, $call, 'no citation note, the page stays text');
        }
    }

    public function testWithAListenerTheCallStreamsAndPassesOnlyTheVisibleText(): void
    {
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::never())->method('chat');
        $ai->expects(self::once())->method('chatStream')
            ->with(self::anything(), self::isCallable(), 7, self::callback(static fn (array $o): bool => 'auto' === $o['tool_choice'] && 1 === \count($o['tools'])))
            ->willReturnCallback(static function (array $messages, callable $chunk): array {
                $chunk(['type' => 'reasoning', 'content' => 'thinking']);
                $chunk(['type' => 'content', 'content' => 'Hel']);
                $chunk('lo.');

                return ['content' => 'Hello.', 'tool_calls' => [], 'facade_charged_cost' => '0.001'];
            });
        $heard = [];

        $reply = $this->model($ai, true)->call($this->state('anthropic'), [], [['type' => 'function', 'function' => ['name' => 'web_search']]], 'auto', static function (string $text) use (&$heard): void {
            $heard[] = $text;
        });

        self::assertSame('Hello.', $reply->content);
        self::assertSame('Hello.', implode('', $heard), 'reasoning is never shown as the answer');
        self::assertSame(1_000, $reply->costMicro);
    }

    /** At a high level a call can think longer than an unstreamed one may be silent. */
    public function testAFinishCallThinksAtTheRunsLevelAndStreams(): void
    {
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::never())->method('chat');
        $ai->expects(self::once())->method('chatStream')
            ->with(self::anything(), self::isCallable(), 7, self::callback(static fn (array $o): bool => true === $o['reasoning'] && 'max' === $o['reasoning_effort'] && 'required' === $o['tool_choice']))
            ->willReturn(['content' => '', 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => ChatLoopTools::FINISH, 'arguments' => '{"result":"Done.","outcome":"done"}']]]]);
        $state = $this->state('anthropic');
        $state->thinking = ['reasoning' => true, 'reasoning_effort' => 'max'];
        $state->mode = ChatRunState::MODE_FINISH;

        $reply = $this->model($ai, true)->call($state, [], [ChatLoopTools::finish()], 'required');

        self::assertSame('Done.', $reply->toolCalls[0]['args']['result']);
    }

    /** The notes have a limit of their own, the wrap-up a fixed reserve: a high level could use up either before a word is written. */
    #[TestWith([ChatRunState::MODE_FREE, 4_000], 'the notes')]
    #[TestWith([ChatRunState::MODE_WRAP_UP, null], 'the wrap-up')]
    public function testTheNotesAndTheWrapUpLeaveTheLevelToTheProvider(string $mode, ?int $ownLimit): void
    {
        $sent = [];
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::never())->method('chatStream');
        $ai->expects(self::once())->method('chat')->willReturnCallback(static function (array $messages, ?int $userId, array $options) use (&$sent): array {
            $sent = $options;

            return ['content' => 'ok'];
        });
        $state = $this->state('openaicompatible');
        $state->thinking = ['reasoning' => true, 'reasoning_effort' => 'max', 'disable_thinking' => true, 'modelFeatures' => ['reasoning']];
        $state->mode = $mode;

        $this->model($ai, true)->call($state, [], [], null, null, $ownLimit);

        self::assertArrayNotHasKey('reasoning', $sent);
        self::assertArrayNotHasKey('reasoning_effort', $sent);
        self::assertTrue($sent['disable_thinking'], 'a model that hides its answer behind thinking never thinks');
    }

    public function testAProviderFailureBecomesAModelFailure(): void
    {
        $ai = $this->createStub(AiFacade::class);
        $ai->method('chat')->willThrowException(new ProviderException('boom', 'anthropic'));

        $this->expectException(ChatRunModelFailed::class);
        $this->model($ai, true)->call($this->state('anthropic'), [], [], null);
    }

    public function testNothingStartsWhileTheLoopIsOff(): void
    {
        $runs = $this->createMock(RunRepository::class);
        $runs->expects(self::never())->method('save');

        $this->expectException(ChatLoopOff::class);
        $this->starter($runs, '0', $this->createStub(MessageBusInterface::class))->start($this->request());
    }

    public function testNothingStartsForAMemberWhileTheLoopIsForAdmins(): void
    {
        $runs = $this->createMock(RunRepository::class);
        $runs->expects(self::never())->method('save');

        $this->expectException(ChatLoopOff::class);
        $this->starter($runs, 'admins', $this->createStub(MessageBusInterface::class))->start($this->request());
    }

    public function testARetriedStartReturnsTheFirstRunAndQueuesOneUnit(): void
    {
        $saved = [];
        $runs = $this->createStub(RunRepository::class);
        $runs->method('save')->willReturnCallback(static function (Run $run) use (&$saved): void {
            $saved[] = $run;
        });
        $queued = 0;
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $m) use (&$queued): Envelope {
            ++$queued;

            return new Envelope($m);
        });
        $starter = $this->starter($runs, '1', $bus);

        $first = $starter->start($this->request('click-1'));
        $again = $starter->start($this->request('click-1'));

        self::assertTrue($first->opened);
        self::assertFalse($again->opened);
        self::assertSame($first->runId, $again->runId);
        self::assertSame(1, $queued);
        self::assertCount(1, $saved);
        self::assertSame(Run::KIND_CHAT, $saved[0]->getKind());
        self::assertSame(Run::STATUS_RUNNING, $saved[0]->getStatus());
        self::assertSame(11, $saved[0]->getChatId());
    }

    public function testARunThatCouldNotOpenLeavesNoRowRunning(): void
    {
        $row = null;
        $runs = $this->createStub(RunRepository::class);
        $runs->method('save')->willReturnCallback(static function (Run $run) use (&$row): void {
            $row = $run;
        });
        $runs->method('findOneByUuid')->willReturnCallback(static function () use (&$row): ?Run {
            return $row;
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('queue down'));

        try {
            $this->starter($runs, '1', $bus)->start($this->request());
            self::fail('The start must fail with the queue.');
        } catch (\RuntimeException) {
        }

        self::assertInstanceOf(Run::class, $row);
        self::assertSame(Run::STATUS_FAILED, $row->getStatus());
        self::assertSame(ChatRunRecords::NOT_STARTED, $row->getOutcome());
    }

    private function starter(RunRepository $runs, string $env, MessageBusInterface $bus): ChatRunStarter
    {
        $clock = new MockClock('2026-11-20 09:00:00');
        $keys = new MemoryRunKeys($clock);

        return new ChatRunStarter(
            new ChatRunStore($keys, $clock),
            new MessengerChatRunUnitBus($bus),
            new ChatRunRecords($runs, $clock, new IncognitoSessions(new MemoryRunKeys($clock)), ChatOfOnePerson::writers()),
            new ChatRunEvents($keys),
            new ChatLoopConfig($this->createStub(ConfigRepository::class), $env),
            $clock,
            $keys,
        );
    }

    private function request(?string $key = null): ChatRunRequest
    {
        return new ChatRunRequest(7, 7, 11, 5, new ChatRunPrompt('anthropic', 'claude-sonnet-5-5', 'de', 'Base', [['role' => 'user', 'content' => 'Hi']]), 'Hi', $key);
    }

    private function model(AiFacade $ai, bool $tools): FacadeChatRunModel
    {
        $loopModels = $this->createStub(ChatLoopModels::class);
        $loopModels->method('sendsTools')->willReturn($tools);

        return new FacadeChatRunModel($ai, $this->createStub(ModelConfigService::class), $loopModels, new ToolCallParser(), new NullLogger());
    }

    private function state(string $provider): ChatRunState
    {
        return new ChatRunState(self::RUN_ID, 7, 11, null, $provider, 'claude-sonnet-5-5', 'en', '', [], 1);
    }
}
