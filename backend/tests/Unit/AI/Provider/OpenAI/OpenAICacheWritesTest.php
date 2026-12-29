<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\OpenAI;

use App\AI\Provider\OpenAIProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * OpenAI charges more for a token it writes to its prompt cache than for plain
 * input. The SDK drops their count from an answer of the Responses API, so
 * these tests start from what OpenAI sends and go through the real SDK.
 */
final class OpenAICacheWritesTest extends TestCase
{
    private const MESSAGES = [['role' => 'user', 'content' => 'Hello']];

    /**
     * @param array<string, int> $details
     */
    #[DataProvider('inputDetails')]
    public function testAnAnswerCarriesTheTokensWrittenToTheCache(array $details, int $written): void
    {
        $answer = $this->provider(new MockResponse((string) json_encode(self::response('completed', $details))))
            ->chat(self::MESSAGES, ['model' => 'gpt-6-luna']);

        self::assertSame('Hi.', $answer['content']);
        self::assertSame(self::usage($details['cached_tokens'], $written), $answer['usage']);
    }

    /**
     * @param array<string, int> $details
     */
    #[DataProvider('inputDetails')]
    public function testAStreamedAnswerCarriesThem(array $details, int $written): void
    {
        self::assertSame(self::usage($details['cached_tokens'], $written), $this->streamed('completed', $details));
    }

    /** It reached its token limit; the prompt was written all the same. */
    public function testAStreamedAnswerThatWasCutOffCarriesThem(): void
    {
        self::assertSame(self::usage(0, 1_800), $this->streamed('incomplete', ['cached_tokens' => 0, 'cache_write_tokens' => 1_800]));
    }

    public function testAPictureAnalysisCarriesThem(): void
    {
        $picture = (string) tempnam(sys_get_temp_dir(), 'pic');
        file_put_contents($picture, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true));

        try {
            $reply = $this->provider(new MockResponse((string) json_encode(self::response('completed', ['cached_tokens' => 0, 'cache_write_tokens' => 1_800]))))
                ->explainImageMetered(basename($picture), 'What is this?', ['model' => 'gpt-6-luna']);
        } finally {
            unlink($picture);
        }

        self::assertSame('Hi.', $reply->content);
        self::assertSame(1_800, $reply->usage['cache_creation_tokens'] ?? 0);
    }

    /**
     * @return iterable<string, array{array<string, int>, int}>
     */
    public static function inputDetails(): iterable
    {
        yield 'part read, part written' => [['cached_tokens' => 1_024, 'cache_write_tokens' => 800], 800];
        yield 'more than the prompt holds' => [['cached_tokens' => 1_900, 'cache_write_tokens' => 1_950], 100];
        yield 'nothing written' => [['cached_tokens' => 1_024, 'cache_write_tokens' => 0], 0];
        yield 'an older model, which names no writes' => [['cached_tokens' => 1_024], 0];
    }

    /**
     * @param array<string, int> $details
     *
     * @return array<string, int>
     */
    private function streamed(string $status, array $details): array
    {
        $events = [
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'Hi.', 'sequence_number' => 1, 'logprobs' => []],
            ['type' => 'response.'.$status, 'sequence_number' => 2, 'response' => self::response($status, $details)],
        ];
        $body = implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
        $text = '';

        $answer = $this->provider(new MockResponse($body, ['response_headers' => ['content-type' => 'text/event-stream']]))->chatStream(
            self::MESSAGES,
            static function (string|array $chunk) use (&$text): void {
                $text .= \is_array($chunk) && 'content' === $chunk['type'] ? $chunk['content'] : '';
            },
            ['model' => 'gpt-6-luna'],
        );

        self::assertSame('Hi.', $text);

        return $answer['usage'];
    }

    private function provider(MockResponse $answer): OpenAIProvider
    {
        // The provider asks for the model first.
        $http = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_ends_with($url, '/responses')
            ? $answer
            : new MockResponse('{"id":"gpt-6-luna","object":"model","created":1,"owned_by":"openai"}'));

        return new OpenAIProvider(new NullLogger(), $http, 'test-openai-key', sys_get_temp_dir());
    }

    /**
     * @param array<string, int> $details
     *
     * @return array<string, mixed>
     */
    private static function response(string $status, array $details): array
    {
        return [
            'id' => 'resp_1',
            'object' => 'response',
            'created_at' => 1_798_000_000,
            'status' => $status,
            'error' => null,
            'incomplete_details' => 'incomplete' === $status ? ['reason' => 'max_output_tokens'] : null,
            'instructions' => null,
            'max_output_tokens' => null,
            'model' => 'gpt-6-luna',
            'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => $status, 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Hi.', 'annotations' => []]]]],
            'parallel_tool_calls' => true,
            'previous_response_id' => null,
            'prompt' => null,
            'reasoning' => null,
            'store' => false,
            'temperature' => 1.0,
            'text' => ['format' => ['type' => 'text']],
            'tool_choice' => 'auto',
            'tools' => [],
            'top_p' => 1.0,
            'truncation' => 'disabled',
            'usage' => ['input_tokens' => 2_000, 'input_tokens_details' => $details, 'output_tokens' => 5, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2_005],
            'user' => null,
            'metadata' => [],
        ];
    }

    /**
     * @return array<string, int>
     */
    private static function usage(int $read, int $written): array
    {
        return ['prompt_tokens' => 2_000, 'completion_tokens' => 5, 'total_tokens' => 2_005, 'cached_tokens' => $read, 'cache_creation_tokens' => $written];
    }
}
