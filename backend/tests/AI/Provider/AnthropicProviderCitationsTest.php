<?php

declare(strict_types=1);

namespace App\Tests\AI\Provider;

use App\AI\Provider\AnthropicProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Pages sent to Claude as `search_result` blocks, and the answer's
 * citations of them as links after the cited text.
 */
final class AnthropicProviderCitationsTest extends TestCase
{
    private const PAGE = 'https://example.org/report?id=7';

    public function testAToolResultOfSearchResultsReachesClaudeAsBlocks(): void
    {
        $captured = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = json_decode((string) ($options['body'] ?? ''), true);

            return new MockResponse((string) json_encode(['content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'usage' => []]), [
                'response_headers' => ['content-type' => 'application/json'],
            ]);
        });
        $blocks = [
            ['type' => 'search_result', 'source' => self::PAGE, 'title' => 'Report', 'content' => [['type' => 'text', 'text' => 'Revenue rose 12%.']], 'citations' => ['enabled' => true]],
        ];

        $this->provider($client)->chat([
            ['role' => 'user', 'content' => 'Revenue?'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'toolu_1', 'type' => 'function', 'function' => ['name' => 'web_fetch', 'arguments' => '{}']]]],
            ['role' => 'tool', 'tool_call_id' => 'toolu_1', 'name' => 'web_fetch', 'content' => $blocks],
        ], ['model' => 'claude-sonnet-5', 'tools' => [['type' => 'function', 'function' => ['name' => 'web_fetch', 'parameters' => ['type' => 'object']]]]]);

        $result = null;
        foreach ($captured['messages'] ?? [] as $message) {
            foreach (\is_array($message['content']) ? $message['content'] : [] as $block) {
                if ('tool_result' === ($block['type'] ?? null)) {
                    $result = $block;
                }
            }
        }
        self::assertNotNull($result);
        self::assertSame('search_result', $result['content'][0]['type']);
        self::assertSame(self::PAGE, $result['content'][0]['source']);
        self::assertSame(['enabled' => true], $result['content'][0]['citations']);
    }

    public function testAnyOtherStructuredToolResultStillReachesClaudeAsText(): void
    {
        $captured = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = json_decode((string) ($options['body'] ?? ''), true);

            return new MockResponse((string) json_encode(['content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'usage' => []]), [
                'response_headers' => ['content-type' => 'application/json'],
            ]);
        });

        $this->provider($client)->chat([
            ['role' => 'user', 'content' => 'Rows?'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'toolu_1', 'type' => 'function', 'function' => ['name' => 'query', 'arguments' => '{}']]]],
            ['role' => 'tool', 'tool_call_id' => 'toolu_1', 'content' => ['rows' => 3]],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'toolu_2', 'type' => 'function', 'function' => ['name' => 'query', 'arguments' => '{}']]]],
            ['role' => 'tool', 'tool_call_id' => 'toolu_2', 'content' => [['type' => 'text', 'text' => 'note'], ['type' => 'search_result', 'source' => self::PAGE, 'title' => 'R', 'content' => []]]],
        ], ['model' => 'claude-sonnet-5', 'tools' => [['type' => 'function', 'function' => ['name' => 'query', 'parameters' => ['type' => 'object']]]]]);

        $results = [];
        foreach ($captured['messages'] as $message) {
            foreach (\is_array($message['content']) ? $message['content'] : [] as $block) {
                if ('tool_result' === ($block['type'] ?? null)) {
                    $results[] = $block['content'];
                }
            }
        }
        self::assertSame('{"rows":3}', $results[0]);
        self::assertIsString($results[1], 'search results mixed with text would be refused, so they go as text');
    }

    public function testAnAnswerLinksEachCitedPageAfterTheTextThatCitesIt(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode([
            'content' => [
                ['type' => 'text', 'text' => 'According to the report, '],
                ['type' => 'text', 'text' => 'revenue rose 12%', 'citations' => [self::citation(self::PAGE), self::citation(self::PAGE)]],
                ['type' => 'text', 'text' => '.'],
            ],
            'stop_reason' => 'end_turn',
            'usage' => [],
        ]), ['response_headers' => ['content-type' => 'application/json']]));

        $result = $this->provider($client)->chat([['role' => 'user', 'content' => 'Revenue?']], ['model' => 'claude-sonnet-5']);

        self::assertSame('According to the report, revenue rose 12% [example.org](https://example.org/report?id=7).', $result['content']);
    }

    public function testAStreamedAnswerLinksTheCitedPageWhenTheCitingBlockEnds(): void
    {
        $sse = $this->sse([
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 5, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Per the report, ']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '', 'citations' => []]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation('https://www.example.com/a_(b)')]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation('javascript:alert(1)')]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation('https://a]b/')]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation('https://ev*il_`x/')]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation("https://example.net/\nx")]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'revenue rose 12%']],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 9]],
            ['type' => 'message_stop'],
        ]);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($sse, ['response_headers' => ['content-type' => 'text/event-stream']]));

        $text = '';
        $this->provider($client)->chatStream([['role' => 'user', 'content' => 'Revenue?']], static function (mixed $chunk) use (&$text): void {
            if (\is_array($chunk) && 'content' === ($chunk['type'] ?? null)) {
                $text .= $chunk['content'];
            }
        }, ['model' => 'claude-sonnet-5']);

        self::assertSame('Per the report, revenue rose 12% [example.com](https://www.example.com/a_%28b%29)', $text);
    }

    public function testAPageIsLinkedOncePerClaimAndEachSiteOnce(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode([
            'content' => [
                ['type' => 'text', 'text' => 'Pipes chain calls.', 'citations' => [self::citation(self::PAGE), self::citation('https://example.org/other')]],
                ['type' => 'text', 'text' => '', 'citations' => [self::citation(self::PAGE)]],
                ['type' => 'text', 'text' => ' URIs parse safely.', 'citations' => [self::citation(self::PAGE), self::citation('https://php.net/uri')]],
            ],
            'stop_reason' => 'end_turn',
            'usage' => [],
        ]), ['response_headers' => ['content-type' => 'application/json']]));

        $result = $this->provider($client)->chat([['role' => 'user', 'content' => 'PHP?']], ['model' => 'claude-sonnet-5']);

        self::assertSame(
            'Pipes chain calls. [example.org]('.self::PAGE.') URIs parse safely. [example.org]('.self::PAGE.') [php.net](https://php.net/uri)',
            $result['content'],
        );
    }

    public function testTheModelsOwnCopyOfALinkJustAddedIsLeftOutOfTheStream(): void
    {
        $page = 'https://www.php.net/releases/8.5/en.php';
        $events = [
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 5, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'citations_delta', 'citation' => self::citation($page)]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Pipes chain calls.']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
        ];
        // The model writes the same link itself, cut into pieces, then goes on.
        foreach ([' [php', '.net](https://www.php', '.net/releases/8.5/en.php)', "\n\n2. [PHP](https://www.php.net/releases/8.5/en.php) ", 'URIs [parse](https://other.example/) safely.'] as $piece) {
            $events[] = ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => $piece]];
        }
        $events[] = ['type' => 'content_block_stop', 'index' => 1];
        $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 9]];
        $client = new MockHttpClient(fn (): MockResponse => new MockResponse($this->sse($events), ['response_headers' => ['content-type' => 'text/event-stream']]));

        $text = '';
        $this->provider($client)->chatStream([['role' => 'user', 'content' => 'PHP?']], static function (mixed $chunk) use (&$text): void {
            if (\is_array($chunk) && 'content' === ($chunk['type'] ?? null)) {
                $text .= $chunk['content'];
            }
        }, ['model' => 'claude-sonnet-5']);

        self::assertSame(
            "Pipes chain calls. [php.net]({$page})\n\n2. [PHP]({$page}) URIs [parse](https://other.example/) safely.",
            $text,
            'only the copy right after the added link goes; one after other words stays',
        );
    }

    public function testTheModelsOwnCopyOfALinkJustAddedIsLeftOutOfTheAnswer(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode([
            'content' => [
                ['type' => 'text', 'text' => 'Revenue rose 12%.', 'citations' => [self::citation(self::PAGE)]],
                ['type' => 'text', 'text' => ' [example.org]('.self::PAGE.') [Report]('.self::PAGE.')'],
                ['type' => 'text', 'text' => "\n\nCosts fell.", 'citations' => [self::citation(self::PAGE)]],
            ],
            'stop_reason' => 'end_turn',
            'usage' => [],
        ]), ['response_headers' => ['content-type' => 'application/json']]));

        $result = $this->provider($client)->chat([['role' => 'user', 'content' => 'Revenue?']], ['model' => 'claude-sonnet-5']);

        self::assertSame('Revenue rose 12%. [example.org]('.self::PAGE.")\n\nCosts fell. [example.org](".self::PAGE.')', $result['content']);
    }

    public function testAPageTheModelLinkedItselfIsNotLinkedAgain(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode([
            'content' => [['type' => 'text', 'text' => 'Revenue rose ([report]('.self::PAGE.'))', 'citations' => [self::citation(self::PAGE)]]],
            'stop_reason' => 'end_turn',
            'usage' => [],
        ]), ['response_headers' => ['content-type' => 'application/json']]));

        $result = $this->provider($client)->chat([['role' => 'user', 'content' => 'Revenue?']], ['model' => 'claude-sonnet-5']);

        self::assertSame('Revenue rose ([report]('.self::PAGE.'))', $result['content']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function citation(string $source): array
    {
        return [
            'type' => 'search_result_location',
            'source' => $source,
            'title' => 'Report',
            'cited_text' => 'Revenue rose 12%.',
            'search_result_index' => 0,
            'start_block_index' => 0,
            'end_block_index' => 0,
        ];
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function sse(array $events): string
    {
        $out = '';
        foreach ($events as $event) {
            $out .= 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n";
        }

        return $out;
    }

    private function provider(MockHttpClient $client): AnthropicProvider
    {
        return new AnthropicProvider($client, new NullLogger(), 'test-key');
    }
}
