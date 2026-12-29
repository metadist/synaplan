<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Translator\GeminiMessagesTranslator;
use App\AI\Messages\Translator\OpenAiMessagesTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What a client is told about the input of a streamed `/v1/messages` answer
 * on a model Synaplan translates (#4141).
 *
 * `message_start` goes out before the upstream has told its prompt tokens,
 * with `input_tokens: 0`. The closing `message_delta` names them, with the
 * split the same answer has when it is not streamed. What the call returns
 * for metering stays what it was.
 */
final class StreamClosingUsageTest extends TestCase
{
    private const CHAT_USAGE = ['prompt_tokens' => 1_000, 'completion_tokens' => 5, 'prompt_tokens_details' => ['cached_tokens' => 800]];
    private const RESPONSES_USAGE = ['input_tokens' => 1_000, 'output_tokens' => 5, 'input_tokens_details' => ['cached_tokens' => 600, 'cache_write_tokens' => 300]];
    private const GEMINI_USAGE = ['promptTokenCount' => 1_000, 'candidatesTokenCount' => 5, 'cachedContentTokenCount' => 200];
    private const GEMINI_4_USAGE = ['promptTokenCount' => 9_000, 'candidatesTokenCount' => 5, 'cachedContentTokenCount' => 5_000];

    /**
     * @param \Closure(): array{0: list<array{event: string, data: array<string, mixed>}>, 1: MessagesUsage}               $stream
     * @param \Closure(): array<string, int>                                                                               $notStreamed the `usage` of the same answer without streaming
     * @param array{input_tokens: int, output_tokens: int, cache_creation_input_tokens: int, cache_read_input_tokens: int} $expected
     */
    #[DataProvider('upstreams')]
    public function testTheClosingEventNamesTheInputTheUpstreamTold(\Closure $stream, \Closure $notStreamed, array $expected): void
    {
        [$events, $returned] = $stream();

        $start = self::only($events, 'message_start');
        self::assertSame(0, $start['message']['usage']['input_tokens'], 'The first event goes out before the upstream has counted.');
        $closing = self::only($events, 'message_delta');
        self::assertSame($expected, $closing['usage']);
        self::assertSame($notStreamed(), $closing['usage'], 'Streamed or not, the answer reports the same usage.');
        self::assertSame($expected, $returned->toAnthropicUsage(), 'What the call returns for metering is not changed.');
    }

    /**
     * @return iterable<string, array{\Closure, \Closure, array<string, int>}>
     */
    public static function upstreams(): iterable
    {
        yield 'Chat Completions' => [
            static fn (): array => self::openAiStream(
                'data: '.json_encode(['choices' => [['index' => 0, 'delta' => ['content' => 'hi']]]], \JSON_THROW_ON_ERROR)."\n\n"
                .'data: '.json_encode(['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']], 'usage' => self::CHAT_USAGE], \JSON_THROW_ON_ERROR)."\n\n"
                ."data: [DONE]\n\n",
                'llama-3.3-70b-versatile',
                'groq',
            ),
            static fn (): array => (new OpenAiMessagesTranslator(new MockHttpClient()))->fromOpenAiResponse([
                'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'hi']]],
                'usage' => self::CHAT_USAGE,
            ], ['model' => 'llama-3.3-70b-versatile'])['usage'],
            ['input_tokens' => 200, 'output_tokens' => 5, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 800],
        ];

        yield 'Responses' => [
            static fn (): array => self::openAiStream(
                "event: response.output_text.delta\ndata: {\"type\":\"response.output_text.delta\",\"delta\":\"hi\"}\n\n"
                ."event: response.completed\n"
                .'data: '.json_encode(['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'status' => 'completed', 'usage' => self::RESPONSES_USAGE]], \JSON_THROW_ON_ERROR)."\n\n",
                'gpt-6-astra',
                'openai',
            ),
            static fn (): array => (new OpenAiMessagesTranslator(new MockHttpClient()))->fromResponsesResponse([
                'id' => 'resp_1',
                'status' => 'completed',
                'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'hi']]]],
                'usage' => self::RESPONSES_USAGE,
            ], ['model' => 'gpt-6-astra'])['usage'],
            ['input_tokens' => 100, 'output_tokens' => 5, 'cache_creation_input_tokens' => 300, 'cache_read_input_tokens' => 600],
        ];

        yield 'Gemini' => [
            static fn (): array => self::geminiStream('gemini-3.5-flash', self::GEMINI_USAGE),
            static fn (): array => self::geminiAnswer('gemini-3.5-flash', self::GEMINI_USAGE),
            ['input_tokens' => 800, 'output_tokens' => 5, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 200],
        ];

        yield 'Gemini 4, which writes to its cache' => [
            static fn (): array => self::geminiStream('gemini-4-neon', self::GEMINI_4_USAGE),
            static fn (): array => self::geminiAnswer('gemini-4-neon', self::GEMINI_4_USAGE),
            ['input_tokens' => 0, 'output_tokens' => 5, 'cache_creation_input_tokens' => 4_000, 'cache_read_input_tokens' => 5_000],
        ];
    }

    /** An upstream that told no prompt count is not reported as "0 tokens read". */
    public function testAnUpstreamThatToldNoInputLeavesTheClosingEventAsItWas(): void
    {
        [$events, $returned] = self::openAiStream(
            'data: '.json_encode(['choices' => [['index' => 0, 'delta' => ['content' => 'hi']]]], \JSON_THROW_ON_ERROR)."\n\n"
            .'data: '.json_encode(['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]], \JSON_THROW_ON_ERROR)."\n\n"
            ."data: [DONE]\n\n",
            'llama-3.3-70b-versatile',
            'groq',
        );

        self::assertSame(['output_tokens'], array_keys(self::only($events, 'message_delta')['usage']));
        self::assertSame(0, $returned->inputTokens);
    }

    public function testTheClosingUsageHoldsTheInputOnlyWhenThereIsOne(): void
    {
        self::assertSame(['output_tokens' => 7], new MessagesUsage(outputTokens: 7)->closingStreamUsage());
        self::assertSame(
            ['input_tokens' => 0, 'output_tokens' => 7, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 30],
            new MessagesUsage(outputTokens: 7, cacheReadTokens: 30)->closingStreamUsage(),
            'A prompt read from the cache alone is an input as well.',
        );
    }

    /**
     * @return array{0: list<array{event: string, data: array<string, mixed>}>, 1: MessagesUsage}
     */
    private static function openAiStream(string $sse, string $model, string $provider): array
    {
        $events = [];
        $returned = (new OpenAiMessagesTranslator(new MockHttpClient(new MockResponse($sse))))->stream(
            ['model' => $model, 'max_tokens' => 64, 'messages' => [['role' => 'user', 'content' => 'hi']]],
            ['api_key' => 'sk_test', 'upstream_url' => 'https://api.anthropic.com', 'provider' => $provider],
            static function (array $event) use (&$events): void {
                $events[] = $event;
            },
        );

        return [$events, $returned];
    }

    /**
     * @param array<string, int> $usageMetadata
     *
     * @return array{0: list<array{event: string, data: array<string, mixed>}>, 1: MessagesUsage}
     */
    private static function geminiStream(string $model, array $usageMetadata): array
    {
        $sse = 'data: '.json_encode([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'hi']]]]],
            'usageMetadata' => $usageMetadata,
        ], \JSON_THROW_ON_ERROR)."\n\n";
        $events = [];
        $returned = (new GeminiMessagesTranslator(new MockHttpClient(new MockResponse($sse))))->stream(
            ['model' => $model, 'max_tokens' => 32, 'messages' => [['role' => 'user', 'content' => 'hi']]],
            ['api_key' => 'k', 'upstream_url' => 'https://generativelanguage.googleapis.com'],
            static function (array $event) use (&$events): void {
                $events[] = $event;
            },
        );

        return [$events, $returned];
    }

    /**
     * @param array<string, int> $usageMetadata
     *
     * @return array<string, int>
     */
    private static function geminiAnswer(string $model, array $usageMetadata): array
    {
        return (new GeminiMessagesTranslator(new MockHttpClient()))->fromGeminiResponse([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'hi']]]]],
            'usageMetadata' => $usageMetadata,
        ], ['model' => $model])['usage'];
    }

    /**
     * @param list<array{event: string, data: array<string, mixed>}> $events
     *
     * @return array<string, mixed>
     */
    private static function only(array $events, string $name): array
    {
        $found = array_values(array_filter($events, static fn (array $event): bool => $name === $event['event']));
        self::assertCount(1, $found, $name);

        return $found[0]['data'];
    }
}
