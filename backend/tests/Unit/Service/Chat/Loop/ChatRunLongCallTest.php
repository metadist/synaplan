<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunAnswer;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunModel;
use App\Service\Chat\Loop\ChatRunModelFailed;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunUnitHandler;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Http\HeartbeatHttpClient;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** One model call that takes longer than the lease of its unit. */
final class ChatRunLongCallTest extends ChatLoopCase
{
    public function testACallLongerThanTheLeaseKeepsItsUnitAndItsAnswer(): void
    {
        $lost = [];
        $calls = 0;
        // A provider that streams for ten minutes and passes nothing on: the model thinks.
        $thinks = function () use (&$lost): \Generator {
            for ($minute = 1; $minute <= 10; ++$minute) {
                $this->clock->sleep(60);
                yield ': ping';
                $lost = [...$lost, ...$this->store->runs()->expiredClaims()];
            }
        };
        $http = new HeartbeatHttpClient(new MockHttpClient(new MockResponse($thinks())), $this->connections);
        $this->build($this->modelThat(static function () use ($http, &$calls): ChatRunReply {
            ++$calls;
            $http->request('POST', 'https://model.test')->getContent();

            return ScriptedChatRunModel::says('200 ways.');
        }));
        $run = $this->open();

        $this->drain();

        self::assertGreaterThan(ChatRunUnitHandler::LEASE_MS, 10 * 60 * 1000);
        self::assertSame([], $lost, 'the reaper has nothing to hand to another worker');
        self::assertSame(1, $calls, 'the call is paid for once');
        self::assertSame(ChatRunEnd::Answered, $this->stored($run->runId)->end);
        self::assertSame('200 ways.', $this->stored($run->runId)->answer);
    }

    /** The worker stood still past its lease, and another one took the unit over and finished it. */
    #[TestWith([false], 'its call comes back with an answer')]
    #[TestWith([true], 'its call comes back as failed')]
    public function testAWorkerThatLostItsUnitAddsNothingToTheRun(bool $fails): void
    {
        $first = true;
        $this->build($this->modelThat(function (ChatRunState $state, callable $onText) use (&$first, $fails): ChatRunReply {
            if (!$first) {
                return ScriptedChatRunModel::says('The one answer.');
            }
            $first = false;
            $this->clock->sleep(ChatRunUnitHandler::LEASE_MS / 1000 + 1);
            $this->bus->dispatch($state->runId, 'step', 1, 0);
            $this->drain();
            // It wakes up in the middle of its answer: the next renewal finds the claim gone.
            $this->connections->tick();
            $onText("A second answer.\n");
            $onText('Its rest.');

            if ($fails) {
                // The try after which a failing call ends the run.
                $state->modelFailures = ChatRunAnswer::MAX_MODEL_FAILURES - 1;
                throw new ChatRunModelFailed('timed out');
            }

            return ScriptedChatRunModel::says('A second answer.');
        }));
        $run = $this->open();

        $this->drain();

        $stored = $this->stored($run->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('The one answer.', $stored->answer);
        $names = $this->eventNames($run->runId);
        self::assertCount(1, array_keys($names, ChatRunEvents::ENDED, true));
        self::assertSame(ChatRunEvents::ENDED, end($names), 'nothing follows the end the other worker wrote');
        self::assertSame(['completed'], $this->synced, 'the answer is delivered once');
    }

    /** The claim ran out during a tool call: what is left of the step belongs to the other worker, which does not repeat the call. */
    public function testAWorkerThatLostItsUnitRunsNoFurtherToolAndMakesNoCall(): void
    {
        $calls = 0;
        $this->build($this->modelThat(static function () use (&$calls): ChatRunReply {
            return 1 === ++$calls
                ? new ChatRunReply('', [['id' => 'a', 'name' => 'slow', 'args' => []], ['id' => 'b', 'name' => 'send', 'args' => []]], 1_000)
                : ScriptedChatRunModel::says('Done.');
        }));
        $this->tools->played['slow'] = function (ChatRunState $state): ChatToolResult {
            $this->clock->sleep(ChatRunUnitHandler::LEASE_MS / 1000 + 1);
            $this->bus->dispatch($state->runId, 'step', 2, 0);
            $this->drain();

            return ChatToolResult::text('ready');
        };
        $run = $this->open();

        $this->drain();

        self::assertSame(['slow', 'send'], array_column($this->tools->runs, 'name'), 'each runs once, the message by the worker that took over');
        self::assertContains(ChatToolResult::UNKNOWN, array_column($this->stored($run->runId)->messages, 'content'));
        self::assertSame(2, $calls);
        self::assertSame('Done.', $this->stored($run->runId)->answer);
    }

    /** Each action is shorter than the lease, both together are longer: the claim is renewed between them. */
    public function testTwoSlowActionsOfOneStepKeepTheUnit(): void
    {
        $calls = 0;
        $this->build($this->modelThat(static function () use (&$calls): ChatRunReply {
            return 1 === ++$calls
                ? new ChatRunReply('', [['id' => 'a', 'name' => 'slow', 'args' => []], ['id' => 'b', 'name' => 'slower', 'args' => []]], 1_000)
                : ScriptedChatRunModel::says('Done.');
        }));
        foreach (['slow', 'slower'] as $name) {
            $this->tools->played[$name] = function () use ($name): ChatToolResult {
                $this->clock->sleep(ChatRunUnitHandler::LEASE_MS / 1000 * 0.6);

                return ChatToolResult::text($name.' is ready');
            };
        }
        $run = $this->open();

        $this->drain();

        self::assertSame(['slow', 'slower'], array_column($this->tools->runs, 'name'));
        self::assertSame('Done.', $this->stored($run->runId)->answer);
        self::assertContains('slower is ready', array_column($this->stored($run->runId)->messages, 'content'));
    }

    /** @param \Closure(ChatRunState, callable(string): void): ChatRunReply $call */
    private function modelThat(\Closure $call): ChatRunModel
    {
        return new class($call) implements ChatRunModel {
            /** @param \Closure(ChatRunState, callable(string): void): ChatRunReply $call */
            public function __construct(private readonly \Closure $call)
            {
            }

            public function call(ChatRunState $state, array $messages, array $tools, ?string $toolChoice, ?callable $onText = null, ?int $maxTokens = null): ChatRunReply
            {
                return ($this->call)($state, $onText ?? static function (string $text): void {
                });
            }
        };
    }
}
