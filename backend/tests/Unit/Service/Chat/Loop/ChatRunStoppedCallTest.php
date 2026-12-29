<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Service\AiFacade;
use App\AI\ToolCalling\ToolCallParser;
use App\Service\Chat\Loop\ChatLoopModels;
use App\Service\Chat\Loop\ChatRunContinuation;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\FacadeChatRunModel;
use App\Service\Exception\StreamCancelledException;
use App\Service\Http\HeartbeatHttpClient;
use App\Service\ModelConfigService;
use App\Service\Usage\AiChatUsageMeter;
use App\Service\Usage\PromptSoFar;
use App\Service\Usage\RecordedUsage;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The person presses Stop while the model of a run is at work: the call ends there, and so does its bill. */
final class ChatRunStoppedCallTest extends ChatLoopCase
{
    /** @var list<string> what the provider still sent */
    private array $sent = [];

    public function testStopEndsACallThatWrites(): void
    {
        $this->provider(function (callable $onChunk, ChatRunState $run): void {
            foreach (["The first part.\n", "The second part.\n", "The third part.\n"] as $i => $text) {
                $this->sent[] = $text;
                $onChunk($text);
                if (0 === $i) {
                    $this->store->runs()->requestCancel($run->runId);
                }
                $this->clock->sleep(1);
            }
        });

        $stopped = $this->runToItsEnd();

        self::assertSame(["The first part.\n", "The second part.\n"], $this->sent, 'the model writes on for a second at most');
        self::assertSame(ChatRunEnd::StoppedByUser, $stopped->end);
        self::assertSame("The first part.\nThe second part.\n", $stopped->said, 'what was written stays');
        self::assertSame(2_100, $stopped->costMicro, 'the call is billed up to the Stop, once');
        self::assertSame(700, $stopped->tokens);
        self::assertSame(1, $stopped->steps);
        self::assertSame(['stopped'], $this->synced);
        self::assertSame([], $this->bus->queued, 'nothing follows a Stop, no second try either');
        $names = $this->eventNames($stopped->runId);
        self::assertSame(ChatRunEvents::ENDED, end($names));
    }

    public function testARunThatGoesOnKnowsWhatItHadWritten(): void
    {
        $this->provider(function (callable $onChunk, ChatRunState $run): void {
            $onChunk("The first part.\n");
            $this->store->runs()->requestCancel($run->runId);
            $this->clock->sleep(1);
            $onChunk('The second');
        });

        $transcript = ChatRunContinuation::transcript($this->runToItsEnd(), false);

        self::assertSame(['user', 'assistant', 'user'], array_column($transcript, 'role'));
        self::assertSame("The first part.\nThe second", $transcript[1]['content']);
    }

    /** No byte of the answer arrives, so only the open request can ask. */
    public function testStopEndsACallWhoseModelThinksInSilence(): void
    {
        $this->provider(function (callable $onChunk, ChatRunState $run): void {
            $thinks = function () use ($run): \Generator {
                for ($minute = 1; $minute <= 10; ++$minute) {
                    $this->clock->sleep(60);
                    $this->sent[] = 'minute '.$minute;
                    if (3 === $minute) {
                        $this->store->runs()->requestCancel($run->runId);
                    }
                    yield ': ping';
                }
            };
            (new HeartbeatHttpClient(new MockHttpClient(new MockResponse($thinks())), $this->connections))->request('POST', 'https://model.test')->getContent();
            $onChunk('An answer nobody waits for.');
        });

        $stopped = $this->runToItsEnd();

        self::assertLessThanOrEqual(4, \count($this->sent));
        self::assertSame(ChatRunEnd::StoppedByUser, $stopped->end);
        self::assertSame('', $stopped->said);
        self::assertSame(2_100, $stopped->costMicro);
    }

    /** Stop came with the last chunk: the answer is complete, and the provider has named what it cost. */
    public function testACallThatIsCompleteKeepsItsAnswerAndItsCounts(): void
    {
        $this->provider(function (callable $onChunk, ChatRunState $run): void {
            $onChunk('The whole answer.');
            $this->store->runs()->requestCancel($run->runId);
            $this->clock->sleep(1);
            $onChunk(['type' => 'finish', 'finish_reason' => 'stop']);
        });

        $ended = $this->runToItsEnd();

        self::assertSame(ChatRunEnd::Answered, $ended->end);
        self::assertSame(9_000, $ended->costMicro);
    }

    /** A stopped call names no tokens at most providers, so the run hands on what the call before it counted. */
    public function testACallKnowsThePromptOfTheCallBeforeIt(): void
    {
        $known = [];
        $ai = $this->createStub(AiFacade::class);
        $ai->method('chatStream')->willReturnCallback(static function (array $messages, callable $onChunk, int $userId, array $options) use (&$known): array {
            $known[] = $options[AiChatUsageMeter::PROMPT_SO_FAR];

            return [
                'content' => 1 === \count($known) ? '' : 'Done.',
                'tool_calls' => 1 === \count($known) ? [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'web_search', 'arguments' => '{"query":"release"}']]] : [],
                'usage' => ['prompt_tokens' => 9_072, 'completion_tokens' => 21, 'total_tokens' => 9_093],
            ];
        });
        $this->build($this->modelBehind($ai));

        $this->runToItsEnd();

        self::assertNull($known[0]);
        self::assertInstanceOf(PromptSoFar::class, $known[1]);
        self::assertSame(9_072, $known[1]->repeated);
        self::assertGreaterThan(0, $known[1]->added, 'the tool call and its result joined the prompt');
    }

    /** An outage of the store must not end a call that is being paid for. */
    public function testACallGoesOnWhileNobodyCanSayWhetherItWasStopped(): void
    {
        $asked = 0;
        $answer = $this->connections->stoppable(function () use (&$asked): bool {
            ++$asked;
            throw new \RuntimeException('The store is away.');
        }, function (): string {
            $this->clock->sleep(1);
            $this->connections->endIfStopped();

            return 'done';
        });

        self::assertSame(1, $asked);
        self::assertSame('done', $answer);
    }

    private function runToItsEnd(): ChatRunState
    {
        $run = $this->open();
        $this->drain();

        return $this->stored($run->runId);
    }

    /**
     * A provider behind the facade, which bills a stopped call and hands the Stop on.
     *
     * @param \Closure(callable(mixed): void, ChatRunState): void $streams
     */
    private function provider(\Closure $streams): void
    {
        $ai = $this->createStub(AiFacade::class);
        $ai->method('chatStream')->willReturnCallback(function (array $messages, callable $onChunk) use ($streams): array {
            $runs = $this->store->runs()->activeRuns();
            self::assertInstanceOf(ChatRunState::class, $runs[0] ?? null);
            try {
                $streams($onChunk, $runs[0]);
            } catch (\Throwable $e) {
                $stop = StreamCancelledException::within($e) ?? throw $e;
                $stop->carryBill(new RecordedUsage('0.002100', '0.001909', 600, 100, 700));

                throw $stop;
            }

            return ['content' => 'The whole answer.', 'facade_charged_cost' => '0.009000'];
        });
        $this->build($this->modelBehind($ai));
    }

    private function modelBehind(AiFacade $ai): FacadeChatRunModel
    {
        $loopModels = $this->createStub(ChatLoopModels::class);
        $loopModels->method('sendsTools')->willReturn(true);

        return new FacadeChatRunModel($ai, $this->createStub(ModelConfigService::class), $loopModels, new ToolCallParser(), new NullLogger(), $this->connections, $this->store);
    }
}
