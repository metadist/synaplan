<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\AI\OpenAI\OpenAiGatewayToolLoop;
use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\AI\Pipeline\UsageHookConfig;
use App\AI\Service\AiFacade;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\Api\OpenAiChatCaller;
use App\Service\Api\OpenAiChatRunner;
use App\Service\Api\OpenAiChatStream;
use App\Service\Api\OpenAiChatTurn;
use App\Service\Http\ConnectionHeartbeat;
use App\Service\RateLimitService;
use App\Service\Usage\AiPipelineMeter;
use App\Service\Usage\CostCalculationService;
use App\Tests\Support\OpenAiGatewayDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

final class OpenAiChatStreamTest extends TestCase
{
    use OpenAiGatewayDoubles;

    private OpenAiChatStream $stream;

    protected function setUp(): void
    {
        $this->stream = new OpenAiChatStream('chatcmpl-1', 1_700_000_000, 'glm');
    }

    public function testTextIsSentAndReasoningIsNot(): void
    {
        $sent = $this->sent(function (): void {
            $this->stream->chunk(['type' => 'reasoning', 'content' => 'let me think']);
            $this->stream->chunk('Hel');
            $this->stream->chunk(['type' => 'content', 'content' => 'lo']);
            $this->stream->chunk(['type' => 'finish', 'finish_reason' => 'length']);
            $this->stream->finish(null);
        });

        self::assertStringNotContainsString('let me think', $sent);
        self::assertSame(['assistant', 'Hel', 'lo', null], array_map(
            static fn (array $event): ?string => $event['choices'][0]['delta']['role'] ?? $event['choices'][0]['delta']['content'] ?? null,
            self::events($sent),
        ));
        self::assertStringContainsString('"finish_reason":"length"', $sent);
        self::assertStringEndsWith("data: [DONE]\n\n", $sent);
        self::assertSame('Hello', $this->stream->answer());
        self::assertFalse($this->stream->interrupted());
    }

    public function testToolCallsEndTheAnswerAsToolCalls(): void
    {
        $sent = $this->sent(function (): void {
            $this->stream->chunk(['type' => 'tool_call_delta', 'index' => 0, 'id' => 'call_1', 'name' => 'read', 'arguments' => '{"path":']);
            $this->stream->chunk(['type' => 'tool_call_delta', 'index' => 0, 'arguments' => '"a.php"}']);
            $this->stream->finish(['prompt_tokens' => 16_252, 'completion_tokens' => 9, 'total_tokens' => 16_261, 'cached_tokens' => 16_192]);
        });

        self::assertStringContainsString('"finish_reason":"tool_calls"', $sent);
        self::assertStringContainsString('"usage":{"prompt_tokens":16252,"completion_tokens":9,"total_tokens":16261,"prompt_tokens_details":{"cached_tokens":16192}}', $sent);
        self::assertSame('[tool_call read({"path":"a.php"})]', $this->stream->answer());
        self::assertSame('', $this->stream->text());
    }

    public function testAnErrorEndsTheStream(): void
    {
        $sent = $this->sent(fn () => $this->stream->fail(['error' => ['message' => 'upstream down']]));

        self::assertSame("data: {\"error\":{\"message\":\"upstream down\"}}\n\ndata: [DONE]\n\n", $sent);
    }

    /**
     * A reasoning model sent nothing visible for 45 seconds in a measured
     * request; a proxy or the client gives up on a stream that long silent.
     */
    public function testASilentModelIsBridgedWithComments(): void
    {
        $clock = new MockClock();
        $connections = new ConnectionHeartbeat($clock, new NullLogger());
        $facade = $this->createStub(AiFacade::class);
        $facade->method('chatStream')->willReturnCallback(static function (array $messages, callable $onChunk) use ($clock, $connections): array {
            for ($second = 0; $second < 45; ++$second) {
                $clock->sleep(1);
                $connections->tick();
            }
            $onChunk('done');

            return ['usage' => []];
        });
        $runner = new OpenAiChatRunner($facade, $this->createStub(OpenAiGatewayToolLoop::class), $connections, $this->issuedToolCalls());
        $turn = new OpenAiChatTurn(new User(), [], [], 'glm', 1, OpenAiChatCaller::of(new Request(), []));

        $sent = $this->sent(function () use ($runner, $turn): void {
            $runner->stream($turn, $this->stream);
            $this->stream->finish(null);
        });

        self::assertSame(4, substr_count($sent, ": keep-alive\n\n"));
        self::assertStringStartsWith(": keep-alive\n\n", $sent);
        self::assertCount(3, self::events($sent), 'a comment is no event');
        self::assertSame('done', $this->stream->answer());
    }

    /** The client may return a result as soon as the stream ends, so the calls are known before that. */
    public function testTheToolCallsAreKnownBeforeTheStreamEnds(): void
    {
        $facade = $this->createStub(AiFacade::class);
        $facade->method('chatStream')->willReturnCallback(static function (array $messages, callable $onChunk): array {
            $onChunk(['type' => 'tool_call_delta', 'index' => 0, 'id' => 'call_1', 'name' => 'read', 'arguments' => '{}']);
            $onChunk(['type' => 'tool_call_delta', 'index' => 0, 'arguments' => '']);
            $onChunk(['type' => 'tool_call_delta', 'index' => 1, 'name' => 'grep', 'arguments' => '{}']);

            return ['usage' => []];
        });
        $runner = $this->chatRunner($facade, $this->createStub(OpenAiGatewayToolLoop::class));
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        $caller = OpenAiChatCaller::of(new Request(), [['role' => 'user', 'content' => 'fix it']]);

        $sent = $this->sent(fn () => $runner->stream(new OpenAiChatTurn($user, [], [], 'glm', 1, $caller), $this->stream));

        self::assertStringNotContainsString('[DONE]', $sent);
        $ids = array_values(array_filter(array_map(static fn (array $event): ?string => $event['choices'][0]['delta']['tool_calls'][0]['id'] ?? null, self::events($sent))));
        self::assertCount(2, $ids, 'a call without an id gets one');
        self::assertSame('call_1', $ids[0]);
        foreach ($ids as $id) {
            self::assertTrue($this->issuedToolCalls()->takeReturns(7, $caller->conversation, [$id]), $id);
        }
    }

    public function testTheToolCallsOfAnAnswerInOnePieceAreKnown(): void
    {
        $facade = $this->createStub(AiFacade::class);
        $facade->method('chat')->willReturn(['tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'read']], ['function' => ['name' => 'grep']]]]);
        $runner = $this->chatRunner($facade, $this->createStub(OpenAiGatewayToolLoop::class));
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        $caller = OpenAiChatCaller::of(new Request(), [['role' => 'user', 'content' => 'fix it']]);

        $runner->complete(new OpenAiChatTurn($user, [], [], 'glm', 1, $caller));

        self::assertTrue($this->issuedToolCalls()->takeReturns(7, $caller->conversation, ['call_1']));
        self::assertFalse($this->issuedToolCalls()->takeReturns(7, $caller->conversation, ['']));
    }

    /** Admission let the step pass without the message limit; the usage hook must not refuse it after all. */
    #[DataProvider('turnKinds')]
    public function testTheUsageHookDoesNotCheckAStepAgain(bool $isStep, bool $refused): void
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn('on');
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturn(['allowed' => false]);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn(new User());
        $meter = new AiPipelineMeter($limits, $this->createStub(CostCalculationService::class), $users, $this->createStub(ModelRepository::class), new UsageHookConfig($config));
        $facade = $this->createStub(AiFacade::class);
        $refusal = null;
        $facade->method('chat')->willReturnCallback(static function () use ($meter, &$refusal): array {
            $refusal = $meter->checkRateLimit(new AiCall(AiCapability::Chat, 'tensorx', 'glm', new AiCallContext(7, AiCallSource::OpenAiApi), new AiCallPayload(), new AiCallOptions()));

            return [];
        });
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $runner = new OpenAiChatRunner($facade, $this->createStub(OpenAiGatewayToolLoop::class), new ConnectionHeartbeat(new MockClock(), new NullLogger()), $this->issuedToolCalls(), $meter);

        $runner->complete(new OpenAiChatTurn($user, [], [], 'glm', 1, OpenAiChatCaller::of(new Request(), []), $isStep));

        self::assertSame($refused, null !== $refusal);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function turnKinds(): iterable
    {
        yield 'a step' => [true, false];
        yield 'a message' => [false, true];
    }

    private function sent(callable $write): string
    {
        ob_start();
        $write();

        return (string) ob_get_clean();
    }

    /** @return list<array<string, mixed>> */
    private static function events(string $sent): array
    {
        preg_match_all('/^data: (\{.*\})$/m', $sent, $matches);

        return array_map(static fn (string $json): array => (array) json_decode($json, true), $matches[1]);
    }
}
