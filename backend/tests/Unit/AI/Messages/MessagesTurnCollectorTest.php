<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\MessagesEventEmitter;
use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\MessagesTurnCollector;
use App\AI\Messages\Translator\GeminiMessagesTranslator;
use App\AI\Messages\Translator\OpenAiMessagesTranslator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * One streamed round of the gateway's tool loop. Its usage is what the run is
 * billed by and what the budget between rounds counts.
 */
final class MessagesTurnCollectorTest extends TestCase
{
    private const BODY = ['max_tokens' => 64, 'messages' => [['role' => 'user', 'content' => 'hi']]];

    /**
     * The real translator names the input in its closing event only, for the
     * client (#4141). The round takes the count its call returns, once: 1,000
     * prompt tokens, not 2,000.
     */
    public function testAnOpenAiRoundIsCountedWithThePromptItsCallReturns(): void
    {
        $sse = 'data: '.json_encode(['choices' => [['index' => 0, 'delta' => ['content' => 'hi']]]], \JSON_THROW_ON_ERROR)."\n\n"
            .'data: '.json_encode([
                'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1_000, 'completion_tokens' => 5, 'prompt_tokens_details' => ['cached_tokens' => 800]],
            ], \JSON_THROW_ON_ERROR)."\n\n"
            ."data: [DONE]\n\n";
        $translator = new OpenAiMessagesTranslator(new MockHttpClient(new MockResponse($sse)));

        $turn = $this->collect(
            static fn (array $body, callable $onChunk): MessagesUsage => $translator->stream(
                $body,
                ['api_key' => 'gsk_test', 'upstream_url' => 'https://api.anthropic.com', 'provider' => 'groq', 'parsed_events' => true],
                $onChunk,
            ),
            ['model' => 'llama-3.3-70b-versatile'] + self::BODY,
        );

        self::assertFalse($turn['error']);
        self::assertSame('end_turn', $turn['stop_reason']);
        self::assertSame([200, 800, 0, 5], $this->counts($turn['usage']));
        self::assertSame(1_000, $turn['usage']->toRateLimitUsage()['prompt_tokens']);
    }

    /** Google charges what a Gemini 4 request writes to its cache: the round names it. */
    public function testAGemini4RoundIsCountedWithTheTokensItReadAndWrote(): void
    {
        $sse = 'data: '.json_encode([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'hi']]]]],
            'usageMetadata' => ['promptTokenCount' => 9_000, 'candidatesTokenCount' => 5, 'cachedContentTokenCount' => 5_000],
        ], \JSON_THROW_ON_ERROR)."\n\n";
        $translator = new GeminiMessagesTranslator(new MockHttpClient(new MockResponse($sse)));

        $turn = $this->collect(
            static fn (array $body, callable $onChunk): MessagesUsage => $translator->stream(
                $body,
                ['api_key' => 'k', 'upstream_url' => 'https://generativelanguage.googleapis.com', 'parsed_events' => true],
                $onChunk,
            ),
            ['model' => 'gemini-4-neon'] + self::BODY,
        );

        self::assertSame([0, 5_000, 4_000, 5], $this->counts($turn['usage']));
        self::assertSame(9_000, $turn['usage']->toRateLimitUsage()['prompt_tokens']);
    }

    /** Anthropic's own events name their input. They are taken as they are, whatever the call returns. */
    public function testARoundWhoseEventsNameTheirInputIsCountedFromTheEvents(): void
    {
        $turn = $this->collect(function (array $body, callable $onChunk): MessagesUsage {
            $this->emitAnswer($onChunk, ['input_tokens' => 120, 'cache_read_input_tokens' => 30, 'cache_creation_input_tokens' => 10, 'output_tokens' => 0], 7);

            return new MessagesUsage(inputTokens: 999, outputTokens: 999, cacheCreationTokens: 999, cacheReadTokens: 999, stopReason: 'max_tokens');
        }, self::BODY);

        self::assertSame([120, 30, 10, 7], $this->counts($turn['usage']));
        self::assertSame('end_turn', $turn['usage']->stopReason);
    }

    /** The output and the stop reason are those of the events the client was sent. */
    public function testOnlyTheInputSideIsTakenFromTheReturnedUsage(): void
    {
        $turn = $this->collect(function (array $body, callable $onChunk): MessagesUsage {
            $this->emitAnswer($onChunk, ['input_tokens' => 0, 'output_tokens' => 0], 7);

            return new MessagesUsage(inputTokens: 200, outputTokens: 999, cacheCreationTokens: 50, cacheReadTokens: 800, stopReason: 'max_tokens', cacheCreation1hTokens: 20);
        }, self::BODY);

        self::assertSame([200, 800, 50, 7], $this->counts($turn['usage']));
        self::assertSame(20, $turn['usage']->cacheCreation1hTokens);
        self::assertSame('end_turn', $turn['usage']->stopReason);
    }

    /** A stream call that returns nothing leaves the round as its events counted it. */
    public function testARoundWithoutAReturnedUsageIsCountedFromItsEvents(): void
    {
        $turn = $this->collect(function (array $body, callable $onChunk): null {
            $this->emitAnswer($onChunk, ['input_tokens' => 0, 'output_tokens' => 0], 7);

            return null;
        }, self::BODY);

        self::assertSame([0, 0, 0, 7], $this->counts($turn['usage']));
    }

    /**
     * @param \Closure(array<string, mixed>, callable(string|array{event: string, data: array<string, mixed>}): void): mixed $stream
     * @param array<string, mixed>                                                                                           $body
     *
     * @return array{content: list<array<string, mixed>>, stop_reason: string|null, usage: MessagesUsage, error: bool, held_stop: array{event: string, data: array<string, mixed>}|null}
     */
    private function collect(\Closure $stream, array $body): array
    {
        $emitter = new MessagesEventEmitter(static function (string|array $chunk): void {
        });

        return (new MessagesTurnCollector($emitter, []))->collect($stream, $body, static fn (array $content): bool => false);
    }

    /**
     * @param callable(string|array{event: string, data: array<string, mixed>}): void $emit
     * @param array<string, int>                                                      $startUsage
     */
    private function emitAnswer(callable $emit, array $startUsage, int $outputTokens): void
    {
        $emit(['event' => 'message_start', 'data' => ['type' => 'message_start', 'message' => [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'usage' => $startUsage,
        ]]]);
        $emit(['event' => 'content_block_start', 'data' => ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]]);
        $emit(['event' => 'content_block_delta', 'data' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'hi']]]);
        $emit(['event' => 'content_block_stop', 'data' => ['type' => 'content_block_stop', 'index' => 0]]);
        $emit(['event' => 'message_delta', 'data' => ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => $outputTokens]]]);
        $emit(['event' => 'message_stop', 'data' => ['type' => 'message_stop']]);
    }

    /**
     * @return array{int, int, int, int} input, cache read, cache written, output
     */
    private function counts(MessagesUsage $usage): array
    {
        return [$usage->inputTokens, $usage->cacheReadTokens, $usage->cacheCreationTokens, $usage->outputTokens];
    }
}
