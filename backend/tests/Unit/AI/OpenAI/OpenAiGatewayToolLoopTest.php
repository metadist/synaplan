<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\OpenAI;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\AI\Messages\Tools\WebSearchTool;
use App\AI\OpenAI\OpenAiGatewayToolCatalog;
use App\AI\OpenAI\OpenAiGatewayToolLoop;
use App\AI\Provider\TestProvider;
use App\AI\Service\AiFacade;
use App\Entity\McpServerConfig;
use App\Entity\User;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpToolRegistry;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use App\Service\Tool\Execution\ToolLimits;
use App\Service\Tool\Loop\SpendGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class OpenAiGatewayToolLoopTest extends TestCase
{
    /** Opts into every Synaplan tool, as `synaplan_tools` would. */
    private const OPT_IN = [OpenAiGatewayToolLoop::SERVER_TOOLS => OpenAiGatewayToolCatalog::SERVER_TOOLS];

    public function testWebSearchIsExecutedAndRePrompted(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(true);
        $search->method('declaration')->willReturn((new WebSearchTool(
            $this->createStub(\App\Plug\WebSearch\WebSearchGateway::class),
            new NullLogger(),
        ))->declaration());
        $search->method('execute')->willReturn([
            'text' => 'Berlin is 18C',
            'isError' => false,
            'query' => 'berlin weather',
            'resultCount' => 1,
        ]);

        $loop = $this->loop($search, mcpEnabled: false);
        $result = $loop->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'TOOLTEST:web_search:{"query":"berlin weather"}']],
            ['model' => 'test-model', 'provider' => 'test', ...self::OPT_IN],
        );

        self::assertSame('Tool result received: Berlin is 18C', $result['content']);
        self::assertSame(['[web_search:berlin weather]'], $result['loop_notes']);
        self::assertSame('stop', $result['finish_reason'] ?? 'stop');
    }

    public function testGatedDemoRequestStillRunsToolsWhenTheHourlyCapIsHit(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(true);
        $search->method('declaration')->willReturn((new WebSearchTool(
            $this->createStub(\App\Plug\WebSearch\WebSearchGateway::class),
            new NullLogger(),
        ))->declaration());
        $search->expects(self::once())->method('execute')->willReturn([
            'text' => 'Berlin is 18C',
            'isError' => false,
            'query' => 'berlin weather',
            'resultCount' => 1,
        ]);
        $rate = $this->createMock(RateLimitService::class);
        $rate->expects(self::never())->method('checkLimit');
        $rate->method('checkCostBudget')->willReturn(['allowed' => true]);

        $loop = $this->loop($search, mcpEnabled: false, rateLimits: $rate);
        $result = $loop->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'TOOLTEST:web_search:{"query":"berlin weather"}']],
            [
                'model' => 'test-model',
                'provider' => 'test',
                ...self::OPT_IN,
                OpenAiGatewayToolLoop::DEMO_HOURLY_CAP_WAIVED => true,
            ],
        );

        self::assertSame('Tool result received: Berlin is 18C', $result['content']);
    }

    public function testUngatedRequestStillSkipsToolsWhenTheHourlyCapIsHit(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(true);
        $search->method('declaration')->willReturn((new WebSearchTool(
            $this->createStub(\App\Plug\WebSearch\WebSearchGateway::class),
            new NullLogger(),
        ))->declaration());
        $search->expects(self::never())->method('execute');
        $rate = $this->createMock(RateLimitService::class);
        $rate->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rate->expects(self::once())
            ->method('checkLimit')
            ->with(self::isInstanceOf(User::class), 'MESSAGES')
            ->willReturn(['allowed' => false]);

        $loop = $this->loop($search, mcpEnabled: false, rateLimits: $rate);
        $result = $loop->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'TOOLTEST:web_search:{"query":"berlin weather"}']],
            ['model' => 'test-model', 'provider' => 'test', ...self::OPT_IN],
        );

        self::assertSame('Tool result received: Rate limit exceeded; tool call skipped.', $result['content']);
    }

    public function testMcpToolIsExecuted(): void
    {
        $server = new McpServerConfig();
        $server->setUserId(4)->setName('local')->setUrl('https://example.test/mcp')->setEnabled(true);
        $ref = new \ReflectionProperty(McpServerConfig::class, 'id');
        $ref->setValue($server, 1);

        $servers = $this->createMock(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturn($server);

        $client = $this->createMock(McpClient::class);
        $client->expects(self::once())->method('callTool')->with($server, 'rag_search', ['q' => 'x'])->willReturn([
            'content' => [['type' => 'text', 'text' => 'rag-hit']],
            'isError' => false,
        ]);

        $adapter = $this->createMock(McpToolCatalogAdapter::class);
        $adapter->method('toAnthropicTools')->willReturn([
            'tools' => [[
                'name' => 'mcp__1__rag_search',
                'description' => 'search',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'mcp__1__rag_search' => [
                    'serverId' => 1,
                    'tool' => 'rag_search',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
        ]);
        $adapter->method('isOurs')->willReturnCallback(
            static fn (string $name): bool => str_starts_with($name, 'mcp__')
        );
        $adapter->method('isMutatingTool')->willReturn(false);

        $mcpConfig = $this->createMock(McpClientConfig::class);
        $mcpConfig->method('isClientEnabled')->willReturn(true);
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(false);
        $gw = $this->createMock(MessagesGatewayConfig::class);
        $gw->method('webSearchMode')->willReturn(MessagesGatewayConfig::WEB_SEARCH_OFF);
        $gw->method('mcpMaxIterations')->willReturn(8);

        $catalog = new OpenAiGatewayToolCatalog($adapter, $mcpConfig, $search, $gw);
        $loop = new OpenAiGatewayToolLoop(
            $catalog,
            $this->facade(),
            $search,
            $client,
            $adapter,
            $servers,
            $gw,
            $this->rateLimits(),
            new NullLogger(),
        );

        $result = $loop->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'TOOLTEST:mcp__1__rag_search:{"q":"x"}']],
            ['model' => 'test-model', 'provider' => 'test', ...self::OPT_IN],
        );

        self::assertSame('Tool result received: rag-hit', $result['content']);
        self::assertSame(['[mcp:1/rag_search]'], $result['loop_notes']);
    }

    public function testClientOwnedToolIsRelayed(): void
    {
        $loop = $this->loop($this->unavailableSearch(), mcpEnabled: false);
        $result = $loop->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'TOOLTEST:get_weather:{"city":"Berlin"}']],
            [
                'model' => 'test-model',
                'provider' => 'test',
                ...self::OPT_IN,
                'tools' => [[
                    'type' => 'function',
                    'function' => ['name' => 'get_weather'],
                ]],
            ],
        );

        self::assertSame('tool_calls', $result['finish_reason']);
        self::assertSame('get_weather', $result['tool_calls'][0]['function']['name']);
    }

    public function testToolChoiceNoneDoesNotInjectOrLoop(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->expects(self::never())->method('execute');
        $search->method('isAvailable')->willReturn(true);

        $loop = $this->loop($search, mcpEnabled: false);
        $result = $loop->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'TOOLTEST:web_search:{"query":"x"}']],
            ['model' => 'test-model', 'provider' => 'test', 'tool_choice' => 'none'],
        );

        // TestProvider only returns tool_calls when tools are present; none
        // skips inject so this is a normal text answer.
        self::assertArrayNotHasKey('tool_calls', $result);
        self::assertNotSame('tool_calls', $result['finish_reason'] ?? 'stop');
    }

    public function testMixedTurnExecutesOwnedThenReturnsClient(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(true);
        $search->method('declaration')->willReturn((new WebSearchTool(
            $this->createStub(\App\Plug\WebSearch\WebSearchGateway::class),
            new NullLogger(),
        ))->declaration());
        $search->expects(self::once())->method('execute')->willReturn([
            'text' => 'ok',
            'isError' => false,
            'query' => 'x',
            'resultCount' => 1,
        ]);

        $facade = $this->createMock(AiFacade::class);
        $facade->method('chat')->willReturn([
            'content' => '',
            'provider' => 'test',
            'model' => 'test-model',
            'finish_reason' => 'tool_calls',
            'tool_calls' => [
                [
                    'id' => 'call_search',
                    'type' => 'function',
                    'function' => ['name' => 'web_search', 'arguments' => '{"query":"x"}'],
                ],
                [
                    'id' => 'call_weather',
                    'type' => 'function',
                    'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Berlin"}'],
                ],
            ],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ]);

        $loop = $this->loop($search, mcpEnabled: false, facade: $facade);
        $result = $loop->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'mixed']],
            [
                'model' => 'test-model',
                'tools' => [[
                    'type' => 'function',
                    'function' => ['name' => 'get_weather'],
                ]],
                ...self::OPT_IN,
            ],
        );

        self::assertSame('tool_calls', $result['finish_reason']);
        self::assertCount(1, $result['tool_calls']);
        self::assertSame('get_weather', $result['tool_calls'][0]['function']['name']);
        self::assertSame(['[web_search:x]'], $result['loop_notes']);
    }

    public function testAMixedTurnReportsTheFacadeChargeOfEveryRound(): void
    {
        $search = $this->searchReturning('ok');
        $round = 0;
        $facade = $this->createMock(AiFacade::class);
        $facade->method('chat')->willReturnCallback(static function () use (&$round): array {
            ++$round;

            return [
                'content' => '',
                'provider' => 'test',
                'model' => 'test-model',
                'finish_reason' => 'tool_calls',
                'tool_calls' => [[
                    'id' => 'call_'.$round,
                    'type' => 'function',
                    'function' => 1 === $round
                        ? ['name' => 'web_search', 'arguments' => '{"query":"x"}']
                        : ['name' => 'get_weather', 'arguments' => '{"city":"Berlin"}'],
                ]],
                'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 1, 'total_tokens' => 10, 'cached_tokens' => 1 === $round ? 3 : 5],
                'facade_metered' => true,
                'facade_charged_cost' => 1 === $round ? '0.001000' : '0.002000',
                'facade_price_known' => true,
            ];
        });

        $result = $this->loop($search, mcpEnabled: false, facade: $facade)->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'mixed']],
            ['model' => 'test-model', 'tools' => [['type' => 'function', 'function' => ['name' => 'get_weather']]], ...self::OPT_IN],
        );

        self::assertSame('tool_calls', $result['finish_reason']);
        self::assertSame('get_weather', $result['tool_calls'][0]['function']['name']);
        self::assertSame('0.003000', $result['facade_charged_cost']);
        self::assertSame(20, $result['usage']['total_tokens']);
        self::assertSame(8, $result['usage']['cached_tokens']);
    }

    public function testEveryCallPastThePerTurnCapGetsASkippedResult(): void
    {
        $search = $this->searchReturning('ok');
        $calls = array_map(static fn (int $n): array => [
            'id' => 'call_'.$n,
            'type' => 'function',
            'function' => ['name' => 'web_search', 'arguments' => '{"query":"q'.$n.'"}'],
        ], range(1, ToolLimits::MAX_TOOLS_PER_TURN + 2));
        $replayed = [];
        $facade = $this->createMock(AiFacade::class);
        $facade->method('chat')->willReturnCallback(static function (array $messages) use ($calls, &$replayed): array {
            if (1 === count($messages)) {
                return ['content' => '', 'provider' => 'test', 'model' => 'test-model', 'finish_reason' => 'tool_calls', 'tool_calls' => $calls];
            }
            $replayed = $messages;

            return ['content' => 'done', 'provider' => 'test', 'model' => 'test-model', 'finish_reason' => 'stop'];
        });

        $result = $this->loop($search, mcpEnabled: false, facade: $facade)->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'many']],
            ['model' => 'test-model', ...self::OPT_IN],
        );

        self::assertSame('done', $result['content']);
        $answered = array_column(array_filter($replayed, static fn (array $m): bool => 'tool' === $m['role']), 'content', 'tool_call_id');
        self::assertSame(array_column($calls, 'id'), array_keys($answered));
        self::assertSame(ToolLimits::SKIPPED_RESULT, $answered['call_17']);
        self::assertSame(ToolLimits::SKIPPED_RESULT, $answered['call_18']);
        self::assertNotSame(ToolLimits::SKIPPED_RESULT, $answered['call_16']);
    }

    public function testStreamSuppressesIntermediateServerRound(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(true);
        $search->method('declaration')->willReturn((new WebSearchTool(
            $this->createStub(\App\Plug\WebSearch\WebSearchGateway::class),
            new NullLogger(),
        ))->declaration());
        $search->method('execute')->willReturn([
            'text' => 'secret-intermediate',
            'isError' => false,
            'query' => 'q',
            'resultCount' => 1,
        ]);

        $loop = $this->loop($search, mcpEnabled: false);
        $emitted = [];
        $meta = $loop->stream(
            $this->user(),
            [['role' => 'user', 'content' => 'TOOLTEST:web_search:{"query":"q"}']],
            static function ($chunk) use (&$emitted): void {
                $emitted[] = $chunk;
            },
            ['model' => 'test-model', 'provider' => 'test', ...self::OPT_IN],
        );

        $visible = '';
        foreach ($emitted as $chunk) {
            if (is_string($chunk)) {
                $visible .= $chunk;
            }
            if (is_array($chunk) && 'tool_call_delta' === ($chunk['type'] ?? '')) {
                self::fail('intermediate server tool_call_delta must not be streamed');
            }
        }
        self::assertSame('Tool result received: secret-intermediate', $visible);
        self::assertSame(['[web_search:q]'], $meta['loop_notes']);
    }

    public function testStreamFinalAnswerArrivesInMultipleChunks(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(true);
        $search->method('declaration')->willReturn((new WebSearchTool(
            $this->createStub(\App\Plug\WebSearch\WebSearchGateway::class),
            new NullLogger(),
        ))->declaration());

        $loop = $this->loop($search, mcpEnabled: false);
        $chunks = [];
        $loop->stream(
            $this->user(),
            [['role' => 'user', 'content' => 'Explain HTTP caching.']],
            static function ($chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
            ['model' => 'test-model', 'provider' => 'test', ...self::OPT_IN],
        );

        $textChunks = array_values(array_filter($chunks, 'is_string'));
        self::assertGreaterThanOrEqual(2, count($textChunks));
        self::assertStringContainsString('explain http caching.', implode('', $textChunks));
        foreach ($chunks as $chunk) {
            if (is_array($chunk) && 'tool_call_delta' === ($chunk['type'] ?? '')) {
                self::fail('a plain answer must not be streamed as tool_call_delta');
            }
        }
    }

    public function testStreamForwardsStructuredContentAndDropsReasoning(): void
    {
        $facade = $this->createMock(AiFacade::class);
        $facade->method('chatStream')->willReturnCallback(
            static function (array $messages, callable $callback, ?int $userId, array $options): array {
                unset($messages, $userId);
                $callback(['type' => 'reasoning', 'content' => 'hidden-thought']);
                $callback(['type' => 'content', 'content' => 'HTTP caching ']);
                $callback(['type' => 'content', 'content' => 'stores responses.']);
                $callback(['type' => 'finish', 'finish_reason' => 'stop']);
                $callback(['type' => 'tool_call_delta', 'index' => 0]);

                return [
                    'content' => 'HTTP caching stores responses.',
                    'provider' => 'test',
                    'model' => is_string($options['model'] ?? null) ? $options['model'] : 'test-model',
                    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2, 'total_tokens' => 3],
                ];
            }
        );

        $loop = $this->loop($this->unavailableSearch(), mcpEnabled: false, facade: $facade);
        $chunks = [];
        $loop->stream(
            $this->user(),
            [['role' => 'user', 'content' => 'Explain HTTP caching.']],
            static function (mixed $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
            ['model' => 'test-model', 'provider' => 'test', ...self::OPT_IN],
        );

        $textChunks = array_values(array_filter($chunks, 'is_string'));
        self::assertGreaterThanOrEqual(2, count($textChunks));
        self::assertSame('HTTP caching stores responses.', implode('', $textChunks));
        $encoded = json_encode($chunks);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('hidden-thought', $encoded);
        foreach ($chunks as $chunk) {
            if (is_array($chunk) && 'tool_call_delta' === ($chunk['type'] ?? '')) {
                self::fail('provider tool_call_delta chunks must not be forwarded');
            }
        }
    }

    public function testStreamClientToolDeltaPreservesThoughtSignature(): void
    {
        $facade = $this->createMock(AiFacade::class);
        $facade->method('chatStream')->willReturn([
            'content' => '',
            'provider' => 'google',
            'model' => 'gemini-4-hydrogen',
            'finish_reason' => 'tool_calls',
            'tool_calls' => [[
                'id' => 'call_weather_1',
                'type' => 'function',
                'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Berlin"}'],
                'thought_signature' => 'sig-hydrogen-stream',
            ]],
            'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 6, 'total_tokens' => 10],
        ]);

        $loop = $this->loop($this->unavailableSearch(), mcpEnabled: false, facade: $facade);
        $deltas = [];
        $loop->stream(
            $this->user(),
            [['role' => 'user', 'content' => 'Weather?']],
            static function (mixed $chunk) use (&$deltas): void {
                if (is_array($chunk) && 'tool_call_delta' === ($chunk['type'] ?? '')) {
                    $deltas[] = $chunk;
                }
            },
            [
                'model' => 'gemini-4-hydrogen',
                'provider' => 'google',
                'tools' => [[
                    'type' => 'function',
                    'function' => ['name' => 'get_weather'],
                ]],
            ],
        );

        self::assertCount(2, $deltas);
        self::assertSame('sig-hydrogen-stream', $deltas[0]['thought_signature'] ?? null);
        self::assertArrayNotHasKey('thought_signature', $deltas[1]);
    }

    public function testWithoutOptInNoSynaplanToolReachesTheModel(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(true);
        $search->expects(self::never())->method('execute');
        $sent = [];
        $facade = $this->createMock(AiFacade::class);
        $facade->method('chat')->willReturnCallback(static function (array $messages, ?int $userId, array $options) use (&$sent): array {
            $sent[] = $options;

            return ['content' => 'plain answer', 'provider' => 'test', 'model' => 'test-model', 'finish_reason' => 'stop'];
        });

        $result = $this->loop($search, mcpEnabled: true, facade: $facade)->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'Weather in Berlin?']],
            ['model' => 'test-model', 'provider' => 'test'],
        );

        self::assertSame('plain answer', $result['content']);
        self::assertCount(1, $sent);
        self::assertArrayNotHasKey('tools', $sent[0]);
        self::assertArrayNotHasKey(OpenAiGatewayToolLoop::SERVER_TOOLS, $sent[0]);
    }

    public function testAForcedToolChoiceHoldsForTheFirstRoundOnly(): void
    {
        $choices = [];
        $facade = $this->createMock(AiFacade::class);
        $facade->method('chat')->willReturnCallback(static function (array $messages, ?int $userId, array $options) use (&$choices): array {
            $choices[] = $options['tool_choice'] ?? null;
            if (1 === count($choices)) {
                return ['content' => '', 'provider' => 'test', 'model' => 'test-model', 'finish_reason' => 'tool_calls', 'tool_calls' => [[
                    'id' => 'call_1',
                    'type' => 'function',
                    'function' => ['name' => 'web_search', 'arguments' => '{"query":"berlin"}'],
                ]]];
            }

            return ['content' => 'Berlin is 18C', 'provider' => 'test', 'model' => 'test-model', 'finish_reason' => 'stop'];
        });

        $result = $this->loop($this->searchReturning('18C'), mcpEnabled: false, facade: $facade)->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'Weather in Berlin?']],
            ['model' => 'test-model', 'provider' => 'test', 'tool_choice' => 'required', OpenAiGatewayToolLoop::SERVER_TOOLS => ['web_search']],
        );

        self::assertSame(['required', 'auto'], $choices);
        self::assertSame('Berlin is 18C', $result['content']);
        self::assertSame('stop', $result['finish_reason'] ?? 'stop');
    }

    public function testABudgetUsedUpAfterTheFirstRoundStopsTheLoopBeforeTheNextPaidCall(): void
    {
        $calls = 0;
        $facade = $this->facade($calls);
        $rate = $this->createMock(RateLimitService::class);
        $rate->method('checkLimit')->willReturn(['allowed' => true]);
        $rate->expects(self::once())->method('checkCostBudget')->willReturn(['allowed' => false]);

        $result = $this->loop($this->searchReturning('Berlin is 18C'), mcpEnabled: false, facade: $facade, rateLimits: $rate)->complete(
            $this->user(),
            [['role' => 'user', 'content' => 'TOOLTEST:web_search:{"query":"berlin weather"}']],
            ['model' => 'test-model', 'provider' => 'test', ...self::OPT_IN],
        );

        self::assertSame(['[web_search:x]'], $result['loop_notes'], 'The note is in the answer already; the metered text must not count it twice.');
        self::assertSame(1, $calls, 'No model round may be paid after the budget ran out.');
        self::assertArrayNotHasKey('tool_calls', $result, 'A server tool call must not reach the client as its own.');
        self::assertSame('stop', $result['finish_reason']);
        self::assertStringEndsWith(SpendGuard::BUDGET_NOTE, $result['content']);
    }

    public function testAStreamEndsWithStopWhenTheBudgetRunsOutBetweenRounds(): void
    {
        $calls = 0;
        $facade = $this->facade($calls);
        $rate = $this->createMock(RateLimitService::class);
        $rate->method('checkLimit')->willReturn(['allowed' => true]);
        $rate->method('checkCostBudget')->willReturn(['allowed' => false]);
        $emitted = [];

        $meta = $this->loop($this->searchReturning('x'), mcpEnabled: false, facade: $facade, rateLimits: $rate)->stream(
            $this->user(),
            [['role' => 'user', 'content' => 'TOOLTEST:web_search:{"query":"q"}']],
            static function ($chunk) use (&$emitted): void {
                $emitted[] = $chunk;
            },
            ['model' => 'test-model', 'provider' => 'test', ...self::OPT_IN],
        );

        self::assertSame(1, $calls, 'No model round may be paid after the budget ran out.');
        self::assertSame(['type' => 'finish', 'finish_reason' => 'stop'], end($emitted));
        self::assertContains("\n\n".SpendGuard::BUDGET_NOTE, $emitted, 'The person must read why the answer stopped, apart from the text before it.');
        self::assertNotContains(SpendGuard::BUDGET_NOTE, $meta['loop_notes'], 'The streamed note is metered with the answer already.');
        foreach ($emitted as $chunk) {
            self::assertFalse(is_array($chunk) && 'tool_call_delta' === ($chunk['type'] ?? null), 'No server tool call may be streamed.');
        }
    }

    private function loop(
        WebSearchTool $search,
        bool $mcpEnabled,
        ?AiFacade $facade = null,
        ?RateLimitService $rateLimits = null,
    ): OpenAiGatewayToolLoop {
        $mcpConfig = $this->createMock(McpClientConfig::class);
        $mcpConfig->method('isClientEnabled')->willReturn($mcpEnabled);
        $gw = $this->createMock(MessagesGatewayConfig::class);
        $gw->method('webSearchMode')->willReturn(
            $search->isAvailable() ? MessagesGatewayConfig::WEB_SEARCH_AUTO : MessagesGatewayConfig::WEB_SEARCH_OFF
        );
        $gw->method('mcpMaxIterations')->willReturn(8);
        $catalog = new OpenAiGatewayToolCatalog(
            new McpToolCatalogAdapter($this->createMock(McpToolRegistry::class)),
            $mcpConfig,
            $search,
            $gw,
        );

        return new OpenAiGatewayToolLoop(
            $catalog,
            $facade ?? $this->facade(),
            $search,
            $this->createMock(McpClient::class),
            new McpToolCatalogAdapter($this->createMock(McpToolRegistry::class)),
            $this->createMock(McpServerConfigRepository::class),
            $gw,
            $rateLimits ?? $this->rateLimits(),
            new NullLogger(),
        );
    }

    private function facade(int &$calls = 0): AiFacade
    {
        $provider = new TestProvider();
        $facade = $this->createMock(AiFacade::class);
        $shape = static function (array $messages, array $options) use ($provider, &$calls): array {
            ++$calls;
            $result = $provider->chat($messages, $options);
            $out = [
                'content' => $result['content'],
                'provider' => 'test',
                'model' => $options['model'] ?? 'test-model',
                'usage' => $result['usage'],
            ];
            if (isset($result['tool_calls'])) {
                $out['tool_calls'] = $result['tool_calls'];
            }
            if (isset($result['finish_reason'])) {
                $out['finish_reason'] = $result['finish_reason'];
            }

            return $out;
        };
        $facade->method('chat')->willReturnCallback(
            static function (array $messages, ?int $userId, array $options) use ($shape): array {
                return $shape($messages, $options);
            }
        );
        $facade->method('chatStream')->willReturnCallback(
            static function (array $messages, callable $callback, ?int $userId, array $options) use ($shape): array {
                $result = $shape($messages, $options);
                $toolCalls = is_array($result['tool_calls'] ?? null) ? $result['tool_calls'] : [];
                if ([] !== $toolCalls) {
                    return $result;
                }

                $content = $result['content'];
                if (strlen($content) > 1) {
                    $mid = intdiv(strlen($content), 2);
                    $callback(substr($content, 0, $mid));
                    $callback(substr($content, $mid));
                } elseif ('' !== $content) {
                    $callback($content);
                }

                return $result;
            }
        );

        return $facade;
    }

    private function searchReturning(string $text): WebSearchTool
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(true);
        $search->method('declaration')->willReturn((new WebSearchTool(
            $this->createStub(\App\Plug\WebSearch\WebSearchGateway::class),
            new NullLogger(),
        ))->declaration());
        $search->method('execute')->willReturn(['text' => $text, 'isError' => false, 'query' => 'x', 'resultCount' => 1]);

        return $search;
    }

    private function unavailableSearch(): WebSearchTool
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->method('isAvailable')->willReturn(false);

        return $search;
    }

    private function rateLimits(): RateLimitService
    {
        $rate = $this->createMock(RateLimitService::class);
        $rate->method('checkLimit')->willReturn(['allowed' => true]);
        $rate->method('checkCostBudget')->willReturn(['allowed' => true]);

        return $rate;
    }

    private function user(): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(4);

        return $user;
    }
}
