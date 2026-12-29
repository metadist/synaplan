<?php

declare(strict_types=1);

namespace App\Tests\AI\Provider;

use App\AI\Provider\AnthropicProvider;
use App\AI\Provider\PromptCacheKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Claude caches nothing without `cache_control`. A chat call that names its
 * conversation gets breakpoints on the system prompt and on the end of the
 * thread; a call that declares tools also on the last one, and on its own
 * end when it may continue as a tool loop. A call without a key stays as it
 * was.
 */
final class AnthropicProviderPromptCacheTest extends TestCase
{
    private const MARK = ['type' => 'ephemeral'];

    public function testAChatTurnMarksTheSystemPromptAndTheThreadBeforeTheCurrentTurn(): void
    {
        $body = $this->chat($this->thread(), [PromptCacheKey::OPTION => PromptCacheKey::forChat(7)]);

        self::assertSame([['type' => 'text', 'text' => 'Stable prompt.', 'cache_control' => self::MARK]], $body['system']);
        self::assertSame([['type' => 'text', 'text' => 'First question?']], $body['messages'][0]['content']);
        self::assertSame([['type' => 'text', 'text' => 'First answer.', 'cache_control' => self::MARK]], $body['messages'][1]['content'], 'the next turn reads up to here');
        self::assertSame(
            [['type' => 'text', 'text' => "<turn_context>\nnow\n</turn_context>\n\nSecond question?"]],
            $body['messages'][2]['content'],
            'the turn context is not replayed, so writing it to the cache would be paid for and never read',
        );
        self::assertSame(2, self::markers($body), 'the system prompt and one message');
    }

    public function testATurnThatMayCallToolsAlsoMarksItsOwnEnd(): void
    {
        $body = $this->chat($this->thread(), [
            PromptCacheKey::OPTION => PromptCacheKey::forChat(7),
            'tools' => [['type' => 'function', 'function' => ['name' => 'web_search', 'parameters' => ['type' => 'object']]]],
        ]);

        self::assertSame(self::MARK, $body['messages'][2]['content'][0]['cache_control'] ?? null, 'the next step of the loop resends this prefix');
        self::assertSame(4, self::markers($body), 'the most Claude takes in one request');
    }

    public function testTheLastToolIsAReadPointOfItsOwn(): void
    {
        $tool = static fn (string $name): array => ['type' => 'function', 'function' => ['name' => $name, 'parameters' => ['type' => 'object']]];

        $body = $this->chat($this->thread(), [
            PromptCacheKey::OPTION => PromptCacheKey::forChat(7),
            'tools' => [$tool('web_search'), $tool('web_fetch')],
        ]);

        self::assertSame(['web_search', 'web_fetch'], array_column($body['tools'], 'name'));
        self::assertArrayNotHasKey('cache_control', $body['tools'][0]);
        self::assertSame(self::MARK, $body['tools'][1]['cache_control'] ?? null, 'the first search results with citations change the system prompt at Claude, and only the tools are read');
    }

    public function testAnOrderForThisCallOnlyStandsBehindTheMarker(): void
    {
        $thread = $this->thread();
        $thread[3]['content'] = [['type' => 'text', 'text' => 'Second question?'], ['type' => 'text', 'text' => 'Search before you answer.']];

        $body = $this->chat($thread, [
            PromptCacheKey::OPTION => PromptCacheKey::forChat(7),
            PromptCacheKey::LAST_BLOCK_ONCE => true,
            'tools' => [['type' => 'function', 'function' => ['name' => 'web_search', 'parameters' => ['type' => 'object']]]],
        ]);

        self::assertSame([
            ['type' => 'text', 'text' => 'Second question?', 'cache_control' => self::MARK],
            ['type' => 'text', 'text' => 'Search before you answer.'],
        ], $body['messages'][2]['content'], 'the next step sends the question again, but not the order');
        self::assertSame(4, self::markers($body));
        self::assertStringNotContainsString(PromptCacheKey::LAST_BLOCK_ONCE, (string) json_encode($body));
    }

    public function testARunStepMarksTheLastToolResultAndNotTheNoteAfterIt(): void
    {
        $messages = [
            ['role' => 'system', 'content' => 'Stable prompt.'],
            ['role' => 'user', 'content' => 'Look it up.'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
                'id' => 'toolu_1', 'type' => 'function', 'function' => ['name' => 'web_search', 'arguments' => '{"q":"x"}'],
            ]]],
            ['role' => 'tool', 'tool_call_id' => 'toolu_1', 'content' => 'Result text.'],
            ['role' => 'user', 'content' => 'Spent so far: $0.01.'],
        ];

        $body = $this->chat($messages, [
            PromptCacheKey::OPTION => PromptCacheKey::forChat(7),
            'tools' => [['type' => 'function', 'function' => ['name' => 'web_search', 'parameters' => ['type' => 'object']]]],
        ]);

        $last = end($body['messages'])['content'];
        self::assertSame('tool_result', $last[0]['type']);
        self::assertSame(self::MARK, $last[0]['cache_control'] ?? null);
        self::assertArrayNotHasKey('cache_control', $last[1], 'the note is said with each call and never kept');
        self::assertSame(self::MARK, $body['messages'][1]['content'][0]['cache_control'] ?? null, 'the tool call before it is a read point too');
    }

    public function testACallWithoutAKeyIsSentAsBefore(): void
    {
        $body = $this->chat($this->thread(), []);

        self::assertSame('Stable prompt.', $body['system']);
        self::assertSame('First answer.', $body['messages'][1]['content']);
        self::assertSame(0, self::markers($body));
    }

    public function testToolsWithoutAKeyCarryNoMarker(): void
    {
        $body = $this->chat($this->thread(), [
            'tools' => [['type' => 'function', 'function' => ['name' => 'web_search', 'parameters' => ['type' => 'object']]]],
        ]);

        self::assertArrayNotHasKey('cache_control', $body['tools'][0]);
        self::assertSame(0, self::markers($body));
    }

    public function testTheStreamedCallIsMarkedToo(): void
    {
        $captured = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = $options['json'] ?? json_decode((string) ($options['body'] ?? ''), true);

            return new MockResponse(self::okStream(), ['response_headers' => ['content-type' => 'text/event-stream']]);
        });

        $this->provider($client)->chatStream($this->thread(), static fn (): null => null, [
            'model' => 'claude-sonnet-4-6',
            PromptCacheKey::OPTION => PromptCacheKey::forChat(7),
            'tools' => [['type' => 'function', 'function' => ['name' => 'web_search', 'parameters' => ['type' => 'object']]]],
        ]);

        self::assertIsArray($captured);
        self::assertSame(self::MARK, $captured['tools'][0]['cache_control'] ?? null);
        self::assertSame(self::MARK, $captured['system'][0]['cache_control'] ?? null);
        self::assertSame(self::MARK, $captured['messages'][1]['content'][0]['cache_control'] ?? null);
        self::assertSame(self::MARK, $captured['messages'][2]['content'][0]['cache_control'] ?? null);
        self::assertSame(4, self::markers($captured));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function thread(): array
    {
        return [
            ['role' => 'system', 'content' => 'Stable prompt.'],
            ['role' => 'user', 'content' => 'First question?'],
            ['role' => 'assistant', 'content' => 'First answer.'],
            ['role' => 'user', 'content' => "<turn_context>\nnow\n</turn_context>\n\nSecond question?"],
        ];
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options
     *
     * @return array<string, mixed>
     */
    private function chat(array $messages, array $options): array
    {
        $captured = null;
        $client = new MockHttpClient(function (string $method, string $url, array $requestOptions) use (&$captured): MockResponse {
            $captured = $requestOptions['json'] ?? json_decode((string) ($requestOptions['body'] ?? ''), true);

            return new MockResponse((string) json_encode([
                'content' => [['type' => 'text', 'text' => 'ok']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ]), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $this->provider($client)->chat($messages, ['model' => 'claude-sonnet-4-6'] + $options);
        self::assertIsArray($captured);

        return $captured;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function markers(array $body): int
    {
        return substr_count((string) json_encode($body), '"cache_control"');
    }

    private function provider(MockHttpClient $client): AnthropicProvider
    {
        return new AnthropicProvider($client, new NullLogger(), 'test-key');
    }

    private static function okStream(): string
    {
        $events = [
            ['message_start', ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 1, 'output_tokens' => 0]]]],
            ['content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]],
            ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'ok']]],
            ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]],
            ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]]],
            ['message_stop', ['type' => 'message_stop']],
        ];
        $sse = '';
        foreach ($events as [$event, $data]) {
            $sse .= 'event: '.$event."\ndata: ".json_encode($data)."\n\n";
        }

        return $sse;
    }
}
