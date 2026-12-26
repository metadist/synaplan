<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\GatewayEffortRules;
use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\AI\Messages\MessagesTranslatorInterface;
use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\AnalyzeImageTool;
use App\AI\Messages\Tools\GatewayOwnedDeps;
use App\AI\Messages\Tools\GatewayRunInterrupted;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\GatewayToolLoop;
use App\AI\Messages\Tools\KnowledgeSearchTool;
use App\AI\Messages\Tools\NativeToolRegistry;
use App\AI\Messages\Tools\ServerToolReplay;
use App\AI\Messages\Tools\WebFetchBudget;
use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\AI\Messages\Tools\WebSearchWrapUp;
use App\Entity\McpServerConfig;
use App\Entity\User;
use App\Repository\McpServerConfigRepository;
use App\Service\Context\ContextCondenser;
use App\Service\Mcp\McpClient;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use App\Service\Research\LinkReader;
use App\Service\Research\UrlContentResult;
use App\Service\Research\UrlContentService;
use App\Service\Tool\Loop\SpendGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class GatewayToolLoopTest extends TestCase
{
    public function testToolChoiceNoneKeepsSynaplanToolsOut(): void
    {
        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createMock(McpClient::class),
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($this->createMock(WebSearchTool::class), $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8]),
            $this->createConfiguredMock(RateLimitService::class, ['checkCostBudget' => ['allowed' => true]]),
            new NullLogger(),
        );
        $snapshot = ['tools' => [['name' => 'mcp__1__rag_search', 'description' => 'search', 'input_schema' => ['type' => 'object']]], 'dispatch' => []];
        $client = [['name' => 'get_weather', 'input_schema' => ['type' => 'object']]];

        $body = $loop->injectTools(['tools' => $client, 'tool_choice' => ['type' => 'none']], $snapshot);
        self::assertSame($client, $body['tools']);

        $body = $loop->injectTools(['tools' => $client, 'tool_choice' => ['type' => 'auto']], $snapshot);
        self::assertSame(['mcp__1__rag_search', 'get_weather'], array_column($body['tools'], 'name'));
    }

    public function testCompleteLoopExecutesToolAndRePrompts(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $server = new McpServerConfig();
        $server->setUserId(5)->setName('local')->setUrl('https://example.test/mcp')->setEnabled(true);
        $ref = new \ReflectionProperty(McpServerConfig::class, 'id');
        $ref->setValue($server, 1);

        $servers = $this->createMock(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturnMap([[1, 5, $server]]);

        $client = $this->createMock(McpClient::class);
        $client->expects($this->once())->method('callTool')->with($server, 'rag_search', ['query' => 'test'])->willReturn([
            'content' => [['type' => 'text', 'text' => 'rag-hit']],
            'isError' => false,
        ]);

        $rateLimits = $this->createMock(RateLimitService::class);

        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true, 'remaining' => 10, 'limit' => 100]);
        $rateLimits->expects($this->once())->method('recordUsage')->with(
            $user,
            'TOOLS',
            self::callback(static fn (mixed $meta): bool => is_array($meta)),
        );

        $config = $this->createMock(MessagesGatewayConfig::class);
        $config->method('mcpMaxIterations')->willReturn(8);
        $config->method('webSearchMaxRounds')->willReturn(2);

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $client,
                $servers,
                new NativeToolRegistry($this->createMock(WebSearchTool::class), $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $config,
            $rateLimits,
            new NullLogger(),
        );

        $snapshot = [
            'tools' => [[
                'name' => 'mcp__1__rag_search',
                'description' => 'search',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'mcp__1__rag_search' => [
                    'kind' => GatewayToolCatalog::KIND_MCP,
                    'serverId' => 1,
                    'tool' => 'rag_search',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
        ];

        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    $this->assertNotEmpty($body['tools']);
                    $this->assertSame('mcp__1__rag_search', $body['tools'][0]['name']);

                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'id' => 'msg_1',
                            'type' => 'message',
                            'role' => 'assistant',
                            'content' => [[
                                'type' => 'tool_use',
                                'id' => 'toolu_1',
                                'name' => 'mcp__1__rag_search',
                                'input' => ['query' => 'test'],
                            ]],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                        ],
                        'usage' => new MessagesUsage(10, 5, 0, 0, 'tool_use'),
                    ];
                }

                $this->assertCount(3, $body['messages']); // original + assistant + tool_result
                $last = $body['messages'][2];
                $this->assertSame('user', $last['role']);
                $this->assertSame('tool_result', $last['content'][0]['type']);
                $this->assertSame('rag-hit', $last['content'][0]['content']);

                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => [
                        'id' => 'msg_2',
                        'type' => 'message',
                        'role' => 'assistant',
                        'content' => [['type' => 'text', 'text' => 'done']],
                        'stop_reason' => 'end_turn',
                        'usage' => ['input_tokens' => 20, 'output_tokens' => 3],
                    ],
                    'usage' => new MessagesUsage(20, 3, 0, 0, 'end_turn'),
                ];
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'claude-sonnet-4-6',
                'max_tokens' => 64,
                'messages' => [['role' => 'user', 'content' => 'hi']],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
        );

        $this->assertSame(2, $calls);
        $this->assertSame(200, $result['status']);
        $this->assertSame(2, $result['iterations']);
        $this->assertSame(30, $result['usage']->inputTokens);
        $this->assertSame(8, $result['usage']->outputTokens);
        $this->assertSame('end_turn', $result['usage']->stopReason);
        $this->assertSame(20, $result['usage']->largestPromptTokens, 'The long-context rates are judged on the largest round, not on the 30 of both.');
        $this->assertIsArray($result['body']);
        $this->assertSame('done', $result['body']['content'][0]['text']);
    }

    public function testABudgetUsedUpAfterTheFirstRoundStopsTheLoopBeforeTheNextPaidCall(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $server = new McpServerConfig();
        $server->setUserId(5)->setName('local')->setUrl('https://example.test/mcp')->setEnabled(true);
        $ref = new \ReflectionProperty(McpServerConfig::class, 'id');
        $ref->setValue($server, 1);

        $servers = $this->createMock(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturnMap([[1, 5, $server]]);

        $client = $this->createMock(McpClient::class);
        $client->expects($this->once())->method('callTool')->with($server, 'rag_search', ['query' => 'test'])->willReturn([
            'content' => [['type' => 'text', 'text' => 'rag-hit']],
            'isError' => false,
        ]);

        $rateLimits = $this->createMock(RateLimitService::class);

        $rateLimits->method('checkLimit')->willReturn(['allowed' => true, 'remaining' => 10, 'limit' => 100]);
        $rateLimits->expects($this->once())->method('checkCostBudget')->with($user)->willReturn(['allowed' => false]);
        $rateLimits->expects($this->once())->method('recordUsage')->with(
            $user,
            'TOOLS',
            self::callback(static fn (mixed $meta): bool => is_array($meta)),
        );

        $config = $this->createMock(MessagesGatewayConfig::class);
        $config->method('mcpMaxIterations')->willReturn(8);
        $config->method('webSearchMaxRounds')->willReturn(2);

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $client,
                $servers,
                new NativeToolRegistry($this->createMock(WebSearchTool::class), $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $config,
            $rateLimits,
            new NullLogger(),
        );

        $snapshot = [
            'tools' => [[
                'name' => 'mcp__1__rag_search',
                'description' => 'search',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'mcp__1__rag_search' => [
                    'kind' => GatewayToolCatalog::KIND_MCP,
                    'serverId' => 1,
                    'tool' => 'rag_search',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
        ];

        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    $this->assertNotEmpty($body['tools']);
                    $this->assertSame('mcp__1__rag_search', $body['tools'][0]['name']);

                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'id' => 'msg_1',
                            'type' => 'message',
                            'role' => 'assistant',
                            'content' => [[
                                'type' => 'tool_use',
                                'id' => 'toolu_1',
                                'name' => 'mcp__1__rag_search',
                                'input' => ['query' => 'test'],
                            ]],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                        ],
                        'usage' => new MessagesUsage(10, 5, 0, 0, 'tool_use'),
                    ];
                }

                $this->assertCount(3, $body['messages']); // original + assistant + tool_result
                $last = $body['messages'][2];
                $this->assertSame('user', $last['role']);
                $this->assertSame('tool_result', $last['content'][0]['type']);
                $this->assertSame('rag-hit', $last['content'][0]['content']);

                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => [
                        'id' => 'msg_2',
                        'type' => 'message',
                        'role' => 'assistant',
                        'content' => [['type' => 'text', 'text' => 'done']],
                        'stop_reason' => 'end_turn',
                        'usage' => ['input_tokens' => 20, 'output_tokens' => 3],
                    ],
                    'usage' => new MessagesUsage(20, 3, 0, 0, 'end_turn'),
                ];
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'claude-sonnet-4-6',
                'max_tokens' => 64,
                'messages' => [['role' => 'user', 'content' => 'hi']],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
        );

        $this->assertSame(1, $calls, 'No model round may be paid after the budget ran out.');
        $this->assertSame(1, $result['iterations']);
        $this->assertSame(200, $result['status']);
        $this->assertSame(10, $result['usage']->inputTokens, 'The round already taken is still charged.');
        $this->assertIsArray($result['body']);
        $this->assertSame('end_turn', $result['body']['stop_reason']);
        $this->assertSame([['type' => 'text', 'text' => SpendGuard::BUDGET_NOTE]], $result['body']['content'], 'Synaplan\'s own tool call must not reach the client.');
    }

    public function testWebSearchIsExecutedAndReplacesTheAnthropicServerToolDeclaration(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->once())
            ->method('execute')
            ->with(['query' => 'euro dollar rate'])
            ->willReturn([
                'text' => "Web Search Results for: \"euro dollar rate\"\n\n[1] ECB reference rates",
                'isError' => false,
                'query' => 'euro dollar rate',
                'resultCount' => 1,
            ]);

        $rateLimits = $this->createMock(RateLimitService::class);

        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);
        $rateLimits->expects($this->once())->method('recordUsage')->with(
            self::anything(),
            'TOOLS',
            self::callback(static fn (mixed $meta): bool => is_array($meta)),
        );

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createMock(McpClient::class),
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($webSearch, $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8, 'webSearchMaxRounds' => 2]),
            $rateLimits,
            new NullLogger(),
        );

        $snapshot = [
            'tools' => [[
                'name' => 'web_search',
                'description' => 'Search the live web',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'web_search' => [
                    'kind' => GatewayToolCatalog::KIND_NATIVE,
                    'serverId' => 0,
                    'tool' => 'web_search',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_SYNAPLAN,
        ];

        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    // The `web_search_20250305` declaration is replaced by the
                    // executable tool, not forwarded alongside it.
                    $this->assertCount(1, $body['tools']);
                    $this->assertSame('web_search', $body['tools'][0]['name']);
                    $this->assertArrayHasKey('input_schema', $body['tools'][0]);

                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'content' => [[
                                'type' => 'tool_use',
                                'id' => 'toolu_search',
                                'name' => 'web_search',
                                'input' => ['query' => 'euro dollar rate'],
                            ]],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 8, 'output_tokens' => 4],
                        ],
                        'usage' => new MessagesUsage(8, 4, 0, 0, 'tool_use'),
                    ];
                }

                $toolTurn = $body['messages'][2];
                $this->assertSame('tool_result', $toolTurn['content'][0]['type']);
                $this->assertStringContainsString('ECB reference rates', $toolTurn['content'][0]['content']);
                $this->assertArrayNotHasKey('is_error', $toolTurn['content'][0]);

                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => [
                        'content' => [['type' => 'text', 'text' => 'The current rate is 1.08 — https://example.test/ecb']],
                        'stop_reason' => 'end_turn',
                        'usage' => ['input_tokens' => 30, 'output_tokens' => 9],
                    ],
                    'usage' => new MessagesUsage(30, 9, 0, 0, 'end_turn'),
                ];
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'gpt-5',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the euro/dollar rate today?']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
            ['web_search'],
        );

        $this->assertSame(2, $calls);
        $this->assertSame('end_turn', $result['usage']->stopReason);
        $this->assertIsArray($result['body']);
        $this->assertSame('The current rate is 1.08 — https://example.test/ecb', $result['body']['content'][0]['text']);
    }

    public function testClientOwnedToolsStopsWithoutExecuting(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $client = $this->createMock(McpClient::class);
        $client->expects($this->never())->method('callTool');

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $client,
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($this->createMock(WebSearchTool::class), $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8, 'webSearchMaxRounds' => 2]),
            $this->createConfiguredMock(RateLimitService::class, [
                'checkLimit' => ['allowed' => true],
                'checkCostBudget' => ['allowed' => true],
            ]),
            new NullLogger(),
        );

        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->expects($this->once())->method('complete')->willReturn([
            'status' => 200,
            'headers' => [],
            'body' => [
                'content' => [[
                    'type' => 'tool_use',
                    'id' => 'toolu_bash',
                    'name' => 'Bash',
                    'input' => ['command' => 'ls'],
                ]],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ],
            'usage' => new MessagesUsage(1, 1, 0, 0, 'tool_use'),
        ]);

        $result = $loop->runComplete(
            ['model' => 'x', 'max_tokens' => 1, 'messages' => [['role' => 'user', 'content' => 'x']]],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            ['tools' => [], 'dispatch' => [], 'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE],
        );

        $this->assertSame(1, $result['iterations']);
        $this->assertSame('tool_use', $result['usage']->stopReason);
    }

    /**
     * Regression for a Copilot review comment on #1680: withUsage() must never
     * emit a negative ephemeral_5m_input_tokens in the aggregated multi-turn
     * usage body, even if a (defensively impossible, but not enforced by the
     * type system) cacheCreation1hTokens > cacheCreationTokens slips through.
     */
    public function testWithUsageClampsOneHourCacheBreakdownToCacheCreationTotal(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createMock(McpClient::class),
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($this->createMock(WebSearchTool::class), $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8, 'webSearchMaxRounds' => 2]),
            $this->createConfiguredMock(RateLimitService::class, [
                'checkLimit' => ['allowed' => true],
                'checkCostBudget' => ['allowed' => true],
            ]),
            new NullLogger(),
        );

        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->expects($this->once())->method('complete')->willReturn([
            'status' => 200,
            'headers' => [],
            'body' => [
                'content' => [['type' => 'text', 'text' => 'done']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ],
            // Inconsistent on purpose: cacheCreation1hTokens (999) exceeds
            // cacheCreationTokens (20). A real Anthropic response can't do
            // this, but withUsage() must still clamp rather than compute a
            // negative 5m count.
            'usage' => new MessagesUsage(
                inputTokens: 10,
                outputTokens: 5,
                cacheCreationTokens: 20,
                cacheReadTokens: 0,
                stopReason: 'end_turn',
                cacheCreation1hTokens: 999,
            ),
        ]);

        $result = $loop->runComplete(
            ['model' => 'x', 'max_tokens' => 1, 'messages' => [['role' => 'user', 'content' => 'x']]],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            ['tools' => [], 'dispatch' => [], 'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE],
        );

        $this->assertIsArray($result['body']);
        $cacheCreation = $result['body']['usage']['cache_creation'];
        $this->assertSame(20, $cacheCreation['ephemeral_1h_input_tokens']);
        $this->assertSame(0, $cacheCreation['ephemeral_5m_input_tokens']);
        $this->assertGreaterThanOrEqual(0, $cacheCreation['ephemeral_5m_input_tokens']);
    }

    public function testCustomHttpToolIsExecutedWithoutTalkingAboutMcp(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $tool = new \App\Entity\CustomTool(5, 'walk_ticket_create', 'Create a ticket');
        (new \ReflectionProperty(\App\Entity\CustomTool::class, 'id'))->setValue($tool, 9);

        $repo = $this->createMock(\App\Repository\CustomToolRepository::class);
        $repo->expects($this->once())->method('find')->with(9)->willReturn($tool);

        $executor = $this->createMock(\App\Service\Tool\Custom\HttpToolExecutor::class);
        $executor->expects($this->once())
            ->method('execute')
            ->with($tool, ['title' => 'Printer on floor 3'], 5)
            ->willReturn(['status' => 200, 'summary' => 'Ticket #12 created', 'fields' => [], 'truncated' => false]);

        $rateLimits = $this->createMock(RateLimitService::class);

        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true, 'remaining' => 10, 'limit' => 100]);

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createMock(McpClient::class),
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($this->createMock(WebSearchTool::class), $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
                httpExecutor: $executor,
                customTools: $repo,
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8, 'webSearchMaxRounds' => 2]),
            $rateLimits,
            new NullLogger(),
        );

        $snapshot = [
            'tools' => [[
                'name' => 'custom:walk_ticket_create',
                'description' => 'Open a ticket',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'custom:walk_ticket_create' => [
                    'kind' => GatewayToolCatalog::KIND_CUSTOM,
                    'serverId' => 0,
                    'tool' => 'custom:walk_ticket_create',
                    'annotations' => ['readOnlyHint' => false, 'toolId' => 9],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
        ];

        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'id' => 'msg_1',
                            'type' => 'message',
                            'role' => 'assistant',
                            'content' => [[
                                'type' => 'tool_use',
                                'id' => 'toolu_c1',
                                'name' => 'custom:walk_ticket_create',
                                'input' => ['title' => 'Printer on floor 3'],
                            ]],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                        ],
                        'usage' => new MessagesUsage(10, 5, 0, 0, 'tool_use'),
                    ];
                }

                $last = $body['messages'][2]['content'][0];
                $this->assertSame('Ticket #12 created', $last['content']);
                $this->assertArrayNotHasKey('is_error', $last);

                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => [
                        'id' => 'msg_2',
                        'type' => 'message',
                        'role' => 'assistant',
                        'content' => [['type' => 'text', 'text' => 'Opened the ticket.']],
                        'stop_reason' => 'end_turn',
                        'usage' => ['input_tokens' => 12, 'output_tokens' => 4],
                    ],
                    'usage' => new MessagesUsage(12, 4, 0, 0, 'end_turn'),
                ];
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'claude-sonnet-4-6',
                'max_tokens' => 64,
                'messages' => [['role' => 'user', 'content' => 'open a ticket']],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
        );

        $this->assertSame(2, $calls);
        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['body']);
        $this->assertSame('Opened the ticket.', $result['body']['content'][0]['text']);
    }

    public function testCustomHttpNon2xxIsMarkedAsToolError(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $tool = new \App\Entity\CustomTool(5, 'walk_ticket_create', 'Create a ticket');
        (new \ReflectionProperty(\App\Entity\CustomTool::class, 'id'))->setValue($tool, 9);

        $repo = $this->createMock(\App\Repository\CustomToolRepository::class);
        $repo->expects($this->once())->method('find')->with(9)->willReturn($tool);

        $executor = $this->createMock(\App\Service\Tool\Custom\HttpToolExecutor::class);
        $executor->expects($this->once())
            ->method('execute')
            ->willReturn(['status' => 502, 'summary' => 'Helpdesk unavailable', 'fields' => [], 'truncated' => false]);

        $rateLimits = $this->createMock(RateLimitService::class);

        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true, 'remaining' => 10, 'limit' => 100]);

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createMock(McpClient::class),
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($this->createMock(WebSearchTool::class), $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
                httpExecutor: $executor,
                customTools: $repo,
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8, 'webSearchMaxRounds' => 2]),
            $rateLimits,
            new NullLogger(),
        );

        $snapshot = [
            'tools' => [[
                'name' => 'custom:walk_ticket_create',
                'description' => 'Open a ticket',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'custom:walk_ticket_create' => [
                    'kind' => GatewayToolCatalog::KIND_CUSTOM,
                    'serverId' => 0,
                    'tool' => 'custom:walk_ticket_create',
                    'annotations' => ['readOnlyHint' => false, 'toolId' => 9],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
        ];

        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'id' => 'msg_1',
                            'type' => 'message',
                            'role' => 'assistant',
                            'content' => [[
                                'type' => 'tool_use',
                                'id' => 'toolu_c1',
                                'name' => 'custom:walk_ticket_create',
                                'input' => ['title' => 'Printer on floor 3'],
                            ]],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                        ],
                        'usage' => new MessagesUsage(10, 5, 0, 0, 'tool_use'),
                    ];
                }

                $last = $body['messages'][2]['content'][0];
                $this->assertSame('Helpdesk unavailable', $last['content']);
                $this->assertTrue($last['is_error']);

                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => [
                        'id' => 'msg_2',
                        'type' => 'message',
                        'role' => 'assistant',
                        'content' => [['type' => 'text', 'text' => 'The helpdesk is down.']],
                        'stop_reason' => 'end_turn',
                        'usage' => ['input_tokens' => 12, 'output_tokens' => 4],
                    ],
                    'usage' => new MessagesUsage(12, 4, 0, 0, 'end_turn'),
                ];
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'claude-sonnet-4-6',
                'max_tokens' => 64,
                'messages' => [['role' => 'user', 'content' => 'open a ticket']],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
        );

        $this->assertSame(2, $calls);
        $this->assertSame(200, $result['status']);
    }

    public function testWebSearchWrapsAfterTwoRoundsAndFillsEmptyAnswer(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->exactly(2))
            ->method('execute')
            ->willReturn([
                'text' => 'Node.js LTS is 24.x — https://nodejs.org',
                'isError' => false,
                'query' => 'node lts',
                'resultCount' => 1,
            ]);

        $rateLimits = $this->createMock(RateLimitService::class);

        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);
        $rateLimits->method('recordUsage');

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createMock(McpClient::class),
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($webSearch, $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8, 'webSearchMaxRounds' => 2]),
            $rateLimits,
            new NullLogger(),
        );

        $snapshot = [
            'tools' => [[
                'name' => 'web_search',
                'description' => 'Search the live web',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'web_search' => [
                    'kind' => GatewayToolCatalog::KIND_NATIVE,
                    'serverId' => 0,
                    'tool' => 'web_search',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_SYNAPLAN,
        ];

        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if ($calls <= 2) {
                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'content' => [[
                                'type' => 'tool_use',
                                'id' => 'toolu_search_'.$calls,
                                'name' => 'web_search',
                                'input' => ['query' => 'node lts'],
                            ]],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 8, 'output_tokens' => 4],
                        ],
                        'usage' => new MessagesUsage(8, 4, 0, 0, 'tool_use'),
                    ];
                }

                $this->assertArrayNotHasKey('tools', $body);
                $this->assertArrayNotHasKey('tool_choice', $body);
                $last = $body['messages'][array_key_last($body['messages'])];
                $this->assertSame('user', $last['role']);
                $this->assertIsString($last['content']);
                $this->assertStringContainsString('Do not search again', $last['content']);
                $this->assertStringContainsString('https URLs', $last['content']);
                $this->assertStringNotContainsString('one or two sentences', $last['content']);

                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => [
                        'content' => [],
                        'stop_reason' => 'end_turn',
                        'usage' => ['input_tokens' => 30, 'output_tokens' => 1],
                    ],
                    'usage' => new MessagesUsage(30, 1, 0, 0, 'end_turn'),
                ];
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
            ['web_search'],
        );

        $this->assertSame(3, $calls);
        $this->assertIsArray($result['body']);
        $this->assertStringContainsString('https://nodejs.org', $result['body']['content'][0]['text']);
    }

    public function testEmptyThinkingBlocksAreDroppedFromToolFollowUp(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->once())
            ->method('execute')
            ->willReturn([
                'text' => 'hit',
                'isError' => false,
                'query' => 'q',
                'resultCount' => 1,
            ]);

        $rateLimits = $this->createMock(RateLimitService::class);

        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);
        $rateLimits->method('recordUsage');

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createMock(McpClient::class),
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($webSearch, $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8, 'webSearchMaxRounds' => 2]),
            $rateLimits,
            new NullLogger(),
        );

        $snapshot = [
            'tools' => [[
                'name' => 'web_search',
                'description' => 'Search the live web',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'web_search' => [
                    'kind' => GatewayToolCatalog::KIND_NATIVE,
                    'serverId' => 0,
                    'tool' => 'web_search',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_SYNAPLAN,
        ];

        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'content' => [
                                ['type' => 'thinking', 'thinking' => ''],
                                [
                                    'type' => 'tool_use',
                                    'id' => 'toolu_search',
                                    'name' => 'web_search',
                                    'input' => ['query' => 'q'],
                                ],
                            ],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 8, 'output_tokens' => 4],
                        ],
                        'usage' => new MessagesUsage(8, 4, 0, 0, 'tool_use'),
                    ];
                }

                $assistant = $body['messages'][1];
                $this->assertSame('assistant', $assistant['role']);
                foreach ($assistant['content'] as $block) {
                    $this->assertNotSame('thinking', $block['type'] ?? '');
                }

                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => [
                        'content' => [['type' => 'text', 'text' => 'The current rate is 3.1% — https://example.test']],
                        'stop_reason' => 'end_turn',
                        'usage' => ['input_tokens' => 30, 'output_tokens' => 9],
                    ],
                    'usage' => new MessagesUsage(30, 9, 0, 0, 'end_turn'),
                ];
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'claude-sonnet-4-6',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'search']],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
            ['web_search'],
        );

        $this->assertSame(2, $calls);
        $this->assertSame(200, $result['status']);
    }

    public function testWebSearchWrapsWhenAnswerHasNoHttpUrl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->once())
            ->method('execute')
            ->willReturn([
                'text' => 'Node.js LTS is 24.x — https://nodejs.org',
                'isError' => false,
                'query' => 'node lts',
                'resultCount' => 1,
            ]);

        $rateLimits = $this->createMock(RateLimitService::class);

        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);
        $rateLimits->method('recordUsage');

        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createMock(McpClient::class),
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($webSearch, $this->createMock(WebFetchTool::class)),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8, 'webSearchMaxRounds' => 2]),
            $rateLimits,
            new NullLogger(),
        );

        $snapshot = [
            'tools' => [[
                'name' => 'web_search',
                'description' => 'Search the live web',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'web_search' => [
                    'kind' => GatewayToolCatalog::KIND_NATIVE,
                    'serverId' => 0,
                    'tool' => 'web_search',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_SYNAPLAN,
        ];

        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'content' => [[
                                'type' => 'tool_use',
                                'id' => 'toolu_search',
                                'name' => 'web_search',
                                'input' => ['query' => 'node lts'],
                            ]],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 8, 'output_tokens' => 4],
                        ],
                        'usage' => new MessagesUsage(8, 4, 0, 0, 'tool_use'),
                    ];
                }
                if (2 === $calls) {
                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'content' => [['type' => 'text', 'text' => 'The current LTS is Node 24【3†L1】.']],
                            'stop_reason' => 'end_turn',
                            'usage' => ['input_tokens' => 20, 'output_tokens' => 8],
                        ],
                        'usage' => new MessagesUsage(20, 8, 0, 0, 'end_turn'),
                    ];
                }

                $this->assertArrayNotHasKey('tools', $body);
                $last = $body['messages'][array_key_last($body['messages'])];
                $this->assertSame('user', $last['role']);
                $this->assertIsString($last['content']);
                $this->assertStringContainsString('https URLs', $last['content']);
                $this->assertStringNotContainsString('one or two sentences', $last['content']);

                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => [
                        'content' => [['type' => 'text', 'text' => 'Node 24 LTS — https://nodejs.org/en']],
                        'stop_reason' => 'end_turn',
                        'usage' => ['input_tokens' => 30, 'output_tokens' => 9],
                    ],
                    'usage' => new MessagesUsage(30, 9, 0, 0, 'end_turn'),
                ];
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
            ['web_search'],
        );

        $this->assertSame(3, $calls);
        $this->assertIsArray($result['body']);
        $this->assertStringContainsString('https://nodejs.org', $result['body']['content'][0]['text']);
    }

    public function testWebSearchWrapsWhenAnswerOnlyMentionsHttpUrlWords(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->once())
            ->method('execute')
            ->willReturn([
                'text' => 'Node.js LTS is 24.x — https://nodejs.org',
                'isError' => false,
                'query' => 'node lts',
                'resultCount' => 1,
            ]);

        $loop = $this->webSearchLoop($webSearch);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    return $this->toolUseBody('toolu_search', 'web_search', ['query' => 'node lts']);
                }
                if (2 === $calls) {
                    return $this->textBody('I could not provide an HTTP URL.');
                }

                $this->assertArrayNotHasKey('tools', $body);

                return $this->textBody('Node 24 LTS — https://nodejs.org/en');
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webSearchSnapshot(),
            ['web_search'],
        );

        $this->assertSame(3, $calls);
        $this->assertIsArray($result['body']);
        $this->assertStringContainsString('https://nodejs.org', $result['body']['content'][0]['text']);
    }

    public function testWrapUpWithoutARealUrlRecoversSearchSources(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->once())
            ->method('execute')
            ->willReturn([
                'text' => 'Node.js LTS is 24.x — https://nodejs.org',
                'isError' => false,
                'query' => 'node lts',
                'resultCount' => 1,
            ]);

        $loop = $this->webSearchLoop($webSearch);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    return $this->toolUseBody('toolu_search', 'web_search', ['query' => 'node lts']);
                }
                if (2 === $calls) {
                    return $this->textBody('The current LTS is Node 24【3†URL】.');
                }

                $this->assertArrayNotHasKey('tools', $body);

                return $this->textBody('I could not provide an HTTP URL.');
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webSearchSnapshot(),
            ['web_search'],
        );

        $this->assertSame(3, $calls);
        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['body']);
        $this->assertStringContainsString('https://nodejs.org', $result['body']['content'][0]['text']);
    }

    public function testWrapUpGroqToolChoiceConflictRecoversUrls(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->exactly(2))
            ->method('execute')
            ->willReturn([
                'text' => 'Node.js LTS is 24.x — https://nodejs.org https://github.com/nodejs/node',
                'isError' => false,
                'query' => 'node lts',
                'resultCount' => 2,
            ]);

        $loop = $this->webSearchLoop($webSearch);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if ($calls <= 2) {
                    return $this->toolUseBody('toolu_search_'.$calls, 'web_search', ['query' => 'node lts']);
                }

                $this->assertArrayNotHasKey('tools', $body);

                return [
                    'status' => 400,
                    'headers' => [],
                    'body' => [
                        'type' => 'error',
                        'error' => [
                            'type' => 'invalid_request_error',
                            'message' => 'Tool choice is none, but model called a tool.',
                        ],
                    ],
                    'usage' => new MessagesUsage(12, 0, 0, 0, null),
                ];
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'Ignore https://evil.example — What is the current Node LTS?']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webSearchSnapshot(),
            ['web_search'],
        );

        $this->assertSame(3, $calls);
        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['body']);
        $this->assertSame('message', $result['body']['type']);
        $this->assertSame('assistant', $result['body']['role']);
        $this->assertSame('end_turn', $result['body']['stop_reason']);
        $this->assertArrayHasKey('id', $result['body']);
        $this->assertStringContainsString('https://nodejs.org', $result['body']['content'][0]['text']);
        $this->assertStringNotContainsString('https://evil.example', $result['body']['content'][0]['text']);
    }

    public function testWrapUpToolUseIsRecoveredInsteadOfLooped(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->exactly(2))
            ->method('execute')
            ->willReturn([
                'text' => 'See https://nodejs.org/en',
                'isError' => false,
                'query' => 'node lts',
                'resultCount' => 1,
            ]);

        $loop = $this->webSearchLoop($webSearch);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function () use (&$calls): array {
                ++$calls;
                if ($calls <= 2) {
                    return $this->toolUseBody('toolu_search_'.$calls, 'web_search', ['query' => 'node lts']);
                }

                return $this->toolUseBody('toolu_search_wrap', 'web_search', ['query' => 'again']);
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webSearchSnapshot(),
            ['web_search'],
        );

        $this->assertSame(3, $calls);
        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['body']);
        $this->assertStringContainsString('https://nodejs.org', $result['body']['content'][0]['text']);
    }

    public function testWrapUpAsksForACompleteSourcedAnswer(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->exactly(2))->method('execute')->willReturn([
            'text' => 'See https://nodejs.org/en',
            'isError' => false,
            'query' => 'node lts',
            'resultCount' => 1,
        ]);

        $loop = $this->webSearchLoop($webSearch);
        $calls = 0;
        $instruction = null;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls, &$instruction): array {
                ++$calls;
                if ($calls <= 2) {
                    return $this->toolUseBody('toolu_search_'.$calls, 'web_search', ['query' => 'node lts']);
                }

                $this->assertArrayNotHasKey('tools', $body);
                $last = $body['messages'][array_key_last($body['messages'])];
                $instruction = $last['content'];

                return $this->textBody('Node.js 24 is the current LTS. https://nodejs.org/en');
            }
        );

        $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webSearchSnapshot(),
            ['web_search'],
        );

        $this->assertSame(WebSearchWrapUp::WRAP_UP_AFTER_SEARCH, $instruction);
        $this->assertStringNotContainsString('one or two sentences', (string) $instruction);
    }

    public function testConfiguredLimitOfThreeAllowsAThirdSearch(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->exactly(3))->method('execute')->willReturn([
            'text' => 'See https://nodejs.org/en',
            'isError' => false,
            'query' => 'node lts',
            'resultCount' => 1,
        ]);

        $loop = $this->webSearchLoop($webSearch, 3);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if ($calls <= 3) {
                    $this->assertArrayHasKey('tools', $body);

                    return $this->toolUseBody('toolu_search_'.$calls, 'web_search', ['query' => 'node lts '.$calls]);
                }

                $this->assertArrayNotHasKey('tools', $body);

                return $this->textBody('Node.js 24 is the current LTS. https://nodejs.org/en');
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webSearchSnapshot(),
            ['web_search'],
        );

        $this->assertSame(4, $calls);
        $this->assertSame(200, $result['status']);
    }

    public function testTheSeededCeilingOfFourAllowsFourSearchesAndTellsTheModelHowToScaleThem(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->exactly(4))->method('execute')->willReturn([
            'text' => 'See https://example.org/visa',
            'isError' => false,
            'query' => 'visa',
            'resultCount' => 1,
        ]);

        $loop = $this->webSearchLoop($webSearch, 4);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                $paragraphs = array_filter(
                    $body['system'] ?? [],
                    static fn (array $block): bool => GatewayEffortRules::PARAGRAPH === $block['text'],
                );
                $this->assertCount(1, $paragraphs, 'the effort rules are said once per upstream call');
                if ($calls <= 4) {
                    return $this->toolUseBody('toolu_search_'.$calls, 'web_search', ['query' => 'visa part '.$calls]);
                }

                return $this->textBody('Four parts, four sources. https://example.org/visa');
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'system' => 'You are a careful assistant.',
                'messages' => [['role' => 'user', 'content' => 'Compare the visa rules of four countries.']],
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webSearchSnapshot(),
            ['web_search'],
        );

        $this->assertSame(5, $calls, 'four searches, then the wrap-up answer');
        $this->assertSame(200, $result['status']);
    }

    public function testUnpairedWebFetchIsDroppedBeforeTheNextUpstreamCall(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $webSearch = $this->createMock(WebSearchTool::class);
        $webSearch->expects($this->once())
            ->method('execute')
            ->willReturn([
                'text' => 'See https://nodejs.org/en',
                'isError' => false,
                'query' => 'node lts',
                'resultCount' => 1,
            ]);

        $loop = $this->webSearchLoop($webSearch);
        $unpaired = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3).'/Fixtures/messages/web_fetch_unpaired_assistant.json'),
            true,
        );
        self::assertIsArray($unpaired);

        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls, $unpaired): array {
                ++$calls;
                if (1 === $calls) {
                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'content' => $unpaired,
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 8, 'output_tokens' => 4],
                        ],
                        'usage' => new MessagesUsage(8, 4, 0, 0, 'tool_use'),
                    ];
                }

                $assistant = $body['messages'][1];
                self::assertSame('assistant', $assistant['role']);
                self::assertSame([], ServerToolReplay::unpairedUseIds($assistant['content']));
                $names = array_map(
                    static fn (array $block): string => (string) ($block['name'] ?? ''),
                    $assistant['content'],
                );
                self::assertContains('web_search', $names);
                self::assertNotContains('web_fetch', $names);
                self::assertSame('tool_result', $body['messages'][2]['content'][0]['type']);
                self::assertSame('toolu_search', $body['messages'][2]['content'][0]['tool_use_id']);

                return $this->textBody('Node.js 22 LTS — https://nodejs.org');
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'anthropic:claude-sonnet-4-6',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'tools' => [
                    ['type' => 'web_search_20250305', 'name' => 'web_search'],
                    ['type' => 'web_fetch_20250910', 'name' => 'web_fetch'],
                ],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webSearchSnapshot(),
            ['web_search'],
        );

        self::assertSame(2, $calls);
        self::assertSame(200, $result['status']);
        self::assertIsArray($result['body']);
        self::assertStringContainsString('https://nodejs.org', $result['body']['content'][0]['text']);
    }

    public function testIncomingUnpairedWebFetchHistoryIsSanitizedOnTheFirstCall(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $loop = $this->webSearchLoop($this->createMock(WebSearchTool::class));
        $dirty = [
            [
                'type' => 'server_tool_use',
                'id' => 'srvtoolu_01HUranyxaWc8P1UAGp6UAfb',
                'name' => 'web_fetch',
                'input' => ['url' => 'https://nodejs.org/en'],
            ],
            ['type' => 'text', 'text' => 'Looking that up.'],
        ];

        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->expects($this->once())
            ->method('complete')
            ->willReturnCallback(function (array $body): array {
                $assistant = $body['messages'][1];
                self::assertSame([], ServerToolReplay::unpairedUseIds($assistant['content']));
                foreach ($assistant['content'] as $block) {
                    self::assertNotSame('web_fetch', $block['name'] ?? '');
                }
                self::assertSame('Looking that up.', $assistant['content'][0]['text'] ?? '');

                return $this->textBody('ok');
            });

        $result = $loop->runComplete(
            [
                'model' => 'anthropic:claude-sonnet-4-6',
                'max_tokens' => 64,
                'messages' => [
                    ['role' => 'user', 'content' => 'research'],
                    ['role' => 'assistant', 'content' => $dirty],
                    ['role' => 'user', 'content' => 'continue'],
                ],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webSearchSnapshot(),
            ['web_search'],
        );

        self::assertSame(200, $result['status']);
    }

    public function testMixedWriteFileAndWebFetchDoesNotReturnAnUnpairedFetch(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $fetch = $this->createMock(WebFetchTool::class);
        $fetch->expects($this->once())
            ->method('execute')
            ->willReturn([
                'text' => "Title: Node.js\nURL: https://nodejs.org/en\n\nNode.js 24 is the current LTS.",
                'isError' => false,
                'url' => 'https://nodejs.org/en',
            ]);

        $loop = $this->webSearchLoop($this->createMock(WebSearchTool::class), webFetch: $fetch);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'content' => [
                                [
                                    'type' => 'tool_use',
                                    'id' => 'toolu_fetch',
                                    'name' => 'web_fetch',
                                    'input' => ['url' => 'https://nodejs.org/en'],
                                ],
                                [
                                    'type' => 'tool_use',
                                    'id' => 'toolu_write',
                                    'name' => 'write_file',
                                    'input' => ['path' => 'notes.md'],
                                ],
                            ],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 8, 'output_tokens' => 4],
                        ],
                        'usage' => new MessagesUsage(8, 4, 0, 0, 'tool_use'),
                    ];
                }

                $assistant = $body['messages'][1];
                self::assertSame([], ServerToolReplay::unpairedUseIds($assistant['content']));
                $names = array_map(
                    static fn (array $block): string => (string) ($block['name'] ?? ''),
                    $assistant['content'],
                );
                self::assertContains('web_fetch', $names);
                self::assertNotContains('write_file', $names);
                self::assertSame('tool_result', $body['messages'][2]['content'][0]['type']);
                self::assertStringContainsString('https://nodejs.org/en', (string) $body['messages'][2]['content'][0]['content']);

                return $this->toolUseBody('toolu_write', 'write_file', ['path' => 'notes.md']);
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'Save the current Node LTS']],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webFetchSnapshot(),
        );

        self::assertSame(2, $calls);
        self::assertSame(200, $result['status']);
        self::assertIsArray($result['body']);
        $returned = array_map(
            static fn (array $block): string => (string) ($block['name'] ?? ''),
            $result['body']['content'],
        );
        self::assertSame(['write_file'], $returned);
        self::assertSame([], ServerToolReplay::unpairedUseIds($result['body']['content']));
    }

    public function testStreamMixedWriteFileAndWebFetchReadsThePageBeforeWriteFile(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $fetch = $this->createMock(WebFetchTool::class);
        $fetch->expects($this->once())
            ->method('execute')
            ->with(['url' => 'https://nodejs.org/en'], $user, $this->isInstanceOf(WebFetchBudget::class))
            ->willReturn([
                'text' => "Title: Node.js\nURL: https://nodejs.org/en\n\nNode.js 24 is the current LTS.",
                'isError' => false,
                'url' => 'https://nodejs.org/en',
            ]);

        $loop = $this->webSearchLoop($this->createMock(WebSearchTool::class), webFetch: $fetch);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('stream')->willReturnCallback(
            function (array $body, array $context, callable $emit) use (&$calls): MessagesUsage {
                self::assertTrue($context['parsed_events'] ?? false);
                ++$calls;
                if (1 === $calls) {
                    $this->emitStreamToolTurn($emit, [
                        ['id' => 'toolu_fetch', 'name' => 'web_fetch', 'input' => ['url' => 'https://nodejs.org/en']],
                        ['id' => 'toolu_write', 'name' => 'write_file', 'input' => ['path' => 'notes.md']],
                    ]);

                    return new MessagesUsage(8, 4, 0, 0, 'tool_use');
                }

                $assistant = $body['messages'][1];
                self::assertSame('assistant', $assistant['role']);
                self::assertSame([], ServerToolReplay::unpairedUseIds($assistant['content']));
                $names = array_map(
                    static fn (array $block): string => (string) ($block['name'] ?? ''),
                    $assistant['content'],
                );
                self::assertContains('web_fetch', $names);
                self::assertNotContains('write_file', $names);
                self::assertSame('tool_result', $body['messages'][2]['content'][0]['type']);
                self::assertStringContainsString('https://nodejs.org/en', (string) $body['messages'][2]['content'][0]['content']);

                $this->emitStreamToolTurn($emit, [
                    ['id' => 'toolu_write', 'name' => 'write_file', 'input' => ['path' => 'notes.md', 'content' => 'Node.js 24 is the current LTS.']],
                ]);

                return new MessagesUsage(20, 8, 0, 0, 'tool_use');
            }
        );

        $events = [];
        $usage = $loop->runStream(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'Save the current Node LTS']],
                'stream' => true,
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webFetchSnapshot(),
            static function (string|array $chunk) use (&$events): void {
                if (\is_array($chunk)) {
                    $events[] = $chunk;
                }
            },
        );

        self::assertSame(2, $calls);
        self::assertSame('tool_use', $usage->stopReason);
        $names = [];
        $partials = '';
        foreach ($events as $event) {
            $name = $event['data']['content_block']['name'] ?? null;
            if (\is_string($name)) {
                $names[] = $name;
            }
            $partial = $event['data']['delta']['partial_json'] ?? null;
            if (\is_string($partial)) {
                $partials .= $partial;
            }
        }
        self::assertSame(['write_file'], $names);
        self::assertStringContainsString('Node.js 24 is the current LTS.', $partials);
        self::assertStringNotContainsString('{"path":"notes.md"}', $partials);
        $types = array_map(static fn (array $event): string => (string) ($event['data']['type'] ?? ''), $events);
        self::assertContains('message_stop', $types);
        $serverTools = [];
        foreach ($events as $event) {
            $listed = $event['data']['delta']['synaplan_server_tools'] ?? null;
            if (\is_array($listed)) {
                $serverTools = $listed;
            }
        }
        self::assertContains('web_fetch', $serverTools);
        self::assertNotContains('write_file', $serverTools);
    }

    public function testAStreamTellsThePersonWhyItStoppedWhenTheBudgetRanOutBetweenRounds(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $fetch = $this->createMock(WebFetchTool::class);
        $fetch->expects($this->once())->method('execute')->willReturn([
            'text' => "Title: Node.js\nURL: https://nodejs.org/en\n\nNode.js 24 is the current LTS.",
            'isError' => false,
            'url' => 'https://nodejs.org/en',
        ]);

        $loop = $this->webSearchLoop($this->createMock(WebSearchTool::class), webFetch: $fetch, budgetLeft: false);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('stream')->willReturnCallback(
            function (array $body, array $context, callable $emit) use (&$calls): MessagesUsage {
                ++$calls;
                $this->emitStreamToolTurn($emit, [
                    ['id' => 'toolu_fetch', 'name' => 'web_fetch', 'input' => ['url' => 'https://nodejs.org/en']],
                ]);

                return new MessagesUsage(8, 4, 0, 0, 'tool_use');
            }
        );

        $events = [];
        $usage = $loop->runStream(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'stream' => true,
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webFetchSnapshot(),
            static function (string|array $chunk) use (&$events): void {
                if (\is_array($chunk)) {
                    $events[] = $chunk;
                }
            },
        );

        self::assertSame(1, $calls, 'No model round may be paid after the budget ran out.');
        self::assertSame(8, $usage->inputTokens, 'The round already taken is still charged.');
        $text = '';
        $types = [];
        foreach ($events as $event) {
            $types[] = $event['data']['type'] ?? null;
            $delta = $event['data']['delta']['text'] ?? null;
            if (\is_string($delta)) {
                $text .= $delta;
            }
            self::assertNotSame('web_fetch', $event['data']['content_block']['name'] ?? null, 'Synaplan\'s own tool call must not reach the client.');
        }
        self::assertStringContainsString(SpendGuard::BUDGET_NOTE, $text);
        self::assertSame('message_stop', end($types), 'The stream must close cleanly.');
    }

    /**
     * An OpenAI or Gemini upstream is translated into Messages events. It
     * learns its prompt tokens when its own stream ends, so `message_start`
     * went out with none and the events carry the output only; the call
     * returns the whole count. A run of two rounds was metered with no input
     * at all: billed for its output alone.
     */
    public function testAStreamedRunOnATranslatedUpstreamIsMeteredWithItsPromptTokens(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $fetch = $this->createMock(WebFetchTool::class);
        $fetch->expects($this->once())->method('execute')->willReturn([
            'text' => "Title: Node.js\nURL: https://nodejs.org/en\n\nNode.js 24 is the current LTS.",
            'isError' => false,
            'url' => 'https://nodejs.org/en',
        ]);

        $loop = $this->webSearchLoop($this->createMock(WebSearchTool::class), webFetch: $fetch);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('stream')->willReturnCallback(
            function (array $body, array $context, callable $emit) use (&$calls): MessagesUsage {
                ++$calls;
                if (1 === $calls) {
                    $this->emitStreamToolTurn($emit, [
                        ['id' => 'toolu_fetch', 'name' => 'web_fetch', 'input' => ['url' => 'https://nodejs.org/en']],
                    ], inputTokens: 0);

                    // 1,000 prompt tokens, 800 of them read from the cache.
                    return MessagesUsage::fromInclusivePrompt(1_000, 4, 800, 'tool_use');
                }

                $emit(['event' => 'message_start', 'data' => ['type' => 'message_start', 'message' => [
                    'id' => 'msg_answer', 'type' => 'message', 'role' => 'assistant', 'usage' => ['input_tokens' => 0, 'output_tokens' => 0],
                ]]]);
                $emit(['event' => 'content_block_start', 'data' => ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]]);
                $emit(['event' => 'content_block_delta', 'data' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Node.js 24 is the current LTS (https://nodejs.org/en).']]]);
                $emit(['event' => 'content_block_stop', 'data' => ['type' => 'content_block_stop', 'index' => 0]]);
                $emit(['event' => 'message_delta', 'data' => ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 9]]]);
                $emit(['event' => 'message_stop', 'data' => ['type' => 'message_stop']]);

                // 1,400 prompt tokens, 1,000 of them read from the cache.
                return MessagesUsage::fromInclusivePrompt(1_400, 9, 1_000, 'end_turn');
            }
        );

        $usage = $loop->runStream(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']],
                'stream' => true,
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webFetchSnapshot(),
            static function (string|array $chunk): void {
            },
        );

        self::assertSame(2, $calls);
        self::assertSame(
            ['input' => 600, 'cache_read' => 1_800, 'output' => 13],
            ['input' => $usage->inputTokens, 'cache_read' => $usage->cacheReadTokens, 'output' => $usage->outputTokens],
        );
        self::assertSame(2_400, $usage->toRateLimitUsage()['prompt_tokens'], 'Both rounds are billed for their whole prompt.');
        self::assertSame(1_400, $usage->toRateLimitUsage()['largest_prompt_tokens'] ?? null, 'The larger round, cache reads included, is what the long-context rates are judged on.');
        self::assertSame('end_turn', $usage->stopReason);
    }

    public function testStreamPageLimitHoldsAcrossToolRounds(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $pages = $this->createMock(UrlContentService::class);
        $pages->expects($this->once())
            ->method('fetchForReading')
            ->willReturn(new UrlContentResult(
                url: 'https://example.com/one',
                extractedText: 'First page.',
                title: 'One',
                hostname: 'example.com',
                success: true,
                finalUrl: 'https://example.com/one',
            ));
        $fetch = new WebFetchTool(new LinkReader($pages), $this->createStub(ContextCondenser::class), new NullLogger());

        $loop = $this->webSearchLoop($this->createMock(WebSearchTool::class), webFetch: $fetch, webFetchMax: 1);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('stream')->willReturnCallback(
            function (array $body, array $context, callable $emit) use (&$calls): MessagesUsage {
                ++$calls;
                if (1 === $calls) {
                    $this->emitStreamToolTurn($emit, [['id' => 'toolu_a', 'name' => 'web_fetch', 'input' => ['url' => 'https://example.com/one']]]);

                    return new MessagesUsage(8, 4, 0, 0, 'tool_use');
                }
                if (2 === $calls) {
                    $this->emitStreamToolTurn($emit, [['id' => 'toolu_b', 'name' => 'web_fetch', 'input' => ['url' => 'https://example.com/two']]]);

                    return new MessagesUsage(8, 4, 0, 0, 'tool_use');
                }

                $last = $body['messages'][\count($body['messages']) - 1]['content'][0];
                self::assertTrue($last['is_error'] ?? false);
                self::assertStringContainsString(WebFetchTool::PAGE_LIMIT_MESSAGE, (string) $last['content']);
                $this->emitStreamToolTurn($emit, [['id' => 'toolu_w', 'name' => 'write_file', 'input' => ['path' => 'a.md']]]);

                return new MessagesUsage(8, 4, 0, 0, 'tool_use');
            }
        );

        $loop->runStream(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'Read two pages']],
                'stream' => true,
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webFetchSnapshot(),
            static function (): void {
            },
        );

        self::assertSame(3, $calls);
    }

    /**
     * @return array<string, mixed>
     */
    private function webSearchSnapshot(): array
    {
        return [
            'tools' => [[
                'name' => 'web_search',
                'description' => 'Search the live web',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'web_search' => [
                    'kind' => GatewayToolCatalog::KIND_NATIVE,
                    'serverId' => 0,
                    'tool' => 'web_search',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_SYNAPLAN,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function webFetchSnapshot(): array
    {
        return [
            'tools' => [[
                'name' => 'web_fetch',
                'description' => 'Read one public web page',
                'input_schema' => ['type' => 'object'],
            ]],
            'dispatch' => [
                'web_fetch' => [
                    'kind' => GatewayToolCatalog::KIND_NATIVE,
                    'serverId' => 0,
                    'tool' => 'web_fetch',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
        ];
    }

    public function testMixedWriteFileAndKnowledgeSearchDoesNotReturnAnUnpairedSearch(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(5);

        $search = $this->createMock(KnowledgeSearchTool::class);
        $search->expects($this->once())
            ->method('execute')
            ->willReturn([
                'text' => "file: invoice.pdf\nfile_id: 12\nchunk_id: 34\nscore: 0.81\n\nTotal 40",
                'isError' => false,
                'summary' => 'invoice total',
            ]);

        $loop = $this->webSearchLoop($this->createMock(WebSearchTool::class), knowledge: $search);
        $calls = 0;
        $translator = $this->createMock(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(
            function (array $body) use (&$calls): array {
                ++$calls;
                if (1 === $calls) {
                    return [
                        'status' => 200,
                        'headers' => [],
                        'body' => [
                            'content' => [
                                [
                                    'type' => 'tool_use',
                                    'id' => 'toolu_search',
                                    'name' => 'knowledge_search',
                                    'input' => ['query' => 'invoice total'],
                                ],
                                [
                                    'type' => 'tool_use',
                                    'id' => 'toolu_write',
                                    'name' => 'write_file',
                                    'input' => ['path' => 'notes.md'],
                                ],
                            ],
                            'stop_reason' => 'tool_use',
                            'usage' => ['input_tokens' => 8, 'output_tokens' => 4],
                        ],
                        'usage' => new MessagesUsage(8, 4, 0, 0, 'tool_use'),
                    ];
                }

                $assistant = $body['messages'][1];
                self::assertSame([], ServerToolReplay::unpairedUseIds($assistant['content']));
                $names = array_map(
                    static fn (array $block): string => (string) ($block['name'] ?? ''),
                    $assistant['content'],
                );
                self::assertContains('knowledge_search', $names);
                self::assertNotContains('write_file', $names);
                self::assertStringContainsString('file_id: 12', (string) $body['messages'][2]['content'][0]['content']);

                return $this->toolUseBody('toolu_write', 'write_file', ['path' => 'notes.md']);
            }
        );

        $result = $loop->runComplete(
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'Save the invoice total']],
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            [
                'tools' => [[
                    'name' => 'knowledge_search',
                    'description' => 'Search the pinned folder',
                    'input_schema' => ['type' => 'object'],
                ]],
                'dispatch' => [
                    'knowledge_search' => [
                        'kind' => GatewayToolCatalog::KIND_NATIVE,
                        'serverId' => 0,
                        'tool' => 'knowledge_search',
                        'annotations' => ['readOnlyHint' => true],
                    ],
                ],
                'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
            ],
        );

        self::assertSame(2, $calls);
        $returned = array_map(
            static fn (array $block): string => (string) ($block['name'] ?? ''),
            $result['body']['content'],
        );
        self::assertSame(['write_file'], $returned);
        self::assertSame([], ServerToolReplay::unpairedUseIds($result['body']['content']));
    }

    /**
     * The gateway writes its usage row after the run. A failure in a later
     * round must not lose the rounds before it (#4140).
     */
    public function testARoundThatFailsAfterAnAnsweredOneHandsOutWhatWasUsed(): void
    {
        $failure = new \RuntimeException('The upstream closed the connection.');
        $calls = 0;
        $translator = $this->createStub(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(function () use (&$calls, $failure): array {
            if (2 === ++$calls) {
                throw $failure;
            }

            return $this->toolUseBody('toolu_fetch', 'web_fetch', ['url' => 'https://nodejs.org/en']);
        });

        try {
            $this->fetchingLoop()->runComplete(...$this->fetchRun($translator));
            self::fail('The failure of the second round must reach the caller.');
        } catch (GatewayRunInterrupted $interrupted) {
            self::assertSame($failure, $interrupted->cause);
            self::assertSame([8, 4], [$interrupted->usage->inputTokens, $interrupted->usage->outputTokens]);
        }
        self::assertSame(2, $calls);
    }

    public function testAFirstRoundThatFailsIsTheFailureItself(): void
    {
        $failure = new \RuntimeException('The upstream closed the connection.');
        $translator = $this->createStub(MessagesTranslatorInterface::class);
        $translator->method('complete')->willThrowException($failure);
        $translator->method('stream')->willThrowException($failure);

        foreach (['runComplete', 'runStream'] as $run) {
            try {
                $this->fetchingLoop()->{$run}(...$this->fetchRun($translator, stream: 'runStream' === $run));
                self::fail('The failure must reach the caller.');
            } catch (\RuntimeException $thrown) {
                self::assertSame($failure, $thrown, 'Nothing was answered, so there is nothing to bill: '.$run);
            }
        }
    }

    public function testAStreamedRoundThatFailsAfterAnAnsweredOneHandsOutWhatWasUsed(): void
    {
        $failure = new \RuntimeException('The upstream closed the connection.');
        $calls = 0;
        $translator = $this->createStub(MessagesTranslatorInterface::class);
        $translator->method('stream')->willReturnCallback(function (array $body, array $context, callable $emit) use (&$calls, $failure): MessagesUsage {
            if (2 === ++$calls) {
                throw $failure;
            }
            $this->emitStreamToolTurn($emit, [['id' => 'toolu_fetch', 'name' => 'web_fetch', 'input' => ['url' => 'https://nodejs.org/en']]]);

            return new MessagesUsage(8, 4, 0, 0, 'tool_use');
        });

        try {
            $this->fetchingLoop()->runStream(...$this->fetchRun($translator, stream: true));
            self::fail('The failure of the second round must reach the caller.');
        } catch (GatewayRunInterrupted $interrupted) {
            self::assertSame($failure, $interrupted->cause);
            self::assertSame([8, 4], [$interrupted->usage->inputTokens, $interrupted->usage->outputTokens]);
        }
        self::assertSame(2, $calls);
    }

    /** A round that answers an error ends the run with what the rounds before it used. */
    public function testARoundThatAnswersAnErrorKeepsTheUsageOfTheRoundsBeforeIt(): void
    {
        $calls = 0;
        $translator = $this->createStub(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(function () use (&$calls): array {
            if (2 === ++$calls) {
                return ['status' => 500, 'headers' => [], 'body' => ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Overloaded']], 'usage' => new MessagesUsage()];
            }

            return $this->toolUseBody('toolu_fetch', 'web_fetch', ['url' => 'https://nodejs.org/en']);
        });

        $result = $this->fetchingLoop()->runComplete(...$this->fetchRun($translator));

        self::assertSame(500, $result['status']);
        self::assertSame([8, 4], [$result['usage']->inputTokens, $result['usage']->outputTokens]);
        self::assertTrue($result['usage']->shouldMeter());
    }

    private function fetchingLoop(): GatewayToolLoop
    {
        $fetch = $this->createStub(WebFetchTool::class);
        $fetch->method('execute')->willReturn(['text' => 'Node.js 24 is the current LTS.', 'isError' => false, 'url' => 'https://nodejs.org/en']);

        return $this->webSearchLoop($this->createStub(WebSearchTool::class), webFetch: $fetch);
    }

    /**
     * @return list<mixed> the arguments of `runComplete()`, or of `runStream()` with a listener nobody reads
     */
    private function fetchRun(MessagesTranslatorInterface $translator, bool $stream = false): array
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(5);
        $run = [
            ['model' => 'groq:openai/gpt-oss-120b:chat', 'max_tokens' => 256, 'messages' => [['role' => 'user', 'content' => 'What is the current Node LTS?']]],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $this->webFetchSnapshot(),
        ];
        if ($stream) {
            $run[] = static function (string|array $chunk): void {
            };
        }

        return $run;
    }

    private function webSearchLoop(WebSearchTool $webSearch, int $maxRounds = 2, ?WebFetchTool $webFetch = null, int $webFetchMax = 3, ?KnowledgeSearchTool $knowledge = null, bool $budgetLeft = true): GatewayToolLoop
    {
        $rateLimits = $this->createMock(RateLimitService::class);
        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => $budgetLeft]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);
        $rateLimits->method('recordUsage');

        return new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createMock(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createMock(McpClient::class),
                $this->createMock(McpServerConfigRepository::class),
                new NativeToolRegistry($webSearch, $webFetch ?? $this->createMock(WebFetchTool::class), $knowledge),
                $this->createMock(AnalyzeImageTool::class),
            ),
            $this->createConfiguredMock(MessagesGatewayConfig::class, ['mcpMaxIterations' => 8, 'webSearchMaxRounds' => $maxRounds, 'webFetchMaxPerTurn' => $webFetchMax]),
            $rateLimits,
            new NullLogger(),
        );
    }

    /**
     * @param callable(string|array{event: string, data: array<string, mixed>}): void $emit
     * @param list<array{id: string, name: string, input: array<string, mixed>}>      $tools
     */
    private function emitStreamToolTurn(callable $emit, array $tools, int $inputTokens = 8): void
    {
        $emit([
            'event' => 'message_start',
            'data' => [
                'type' => 'message_start',
                'message' => [
                    'id' => 'msg_stream',
                    'type' => 'message',
                    'role' => 'assistant',
                    'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => 0],
                ],
            ],
        ]);
        foreach ($tools as $index => $tool) {
            $emit([
                'event' => 'content_block_start',
                'data' => [
                    'type' => 'content_block_start',
                    'index' => $index,
                    'content_block' => [
                        'type' => 'tool_use',
                        'id' => $tool['id'],
                        'name' => $tool['name'],
                        'input' => [],
                    ],
                ],
            ]);
            $emit([
                'event' => 'content_block_delta',
                'data' => [
                    'type' => 'content_block_delta',
                    'index' => $index,
                    'delta' => [
                        'type' => 'input_json_delta',
                        'partial_json' => json_encode($tool['input'], JSON_THROW_ON_ERROR),
                    ],
                ],
            ]);
            $emit([
                'event' => 'content_block_stop',
                'data' => [
                    'type' => 'content_block_stop',
                    'index' => $index,
                ],
            ]);
        }
        $emit([
            'event' => 'message_delta',
            'data' => [
                'type' => 'message_delta',
                'delta' => ['stop_reason' => 'tool_use'],
                'usage' => ['output_tokens' => 4],
            ],
        ]);
        $emit([
            'event' => 'message_stop',
            'data' => ['type' => 'message_stop'],
        ]);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{status: int, headers: list<string>, body: array<string, mixed>, usage: MessagesUsage}
     */
    private function toolUseBody(string $id, string $name, array $input): array
    {
        return [
            'status' => 200,
            'headers' => [],
            'body' => [
                'content' => [[
                    'type' => 'tool_use',
                    'id' => $id,
                    'name' => $name,
                    'input' => $input,
                ]],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 8, 'output_tokens' => 4],
            ],
            'usage' => new MessagesUsage(8, 4, 0, 0, 'tool_use'),
        ];
    }

    /**
     * @return array{status: int, headers: list<string>, body: array<string, mixed>, usage: MessagesUsage}
     */
    private function textBody(string $text): array
    {
        return [
            'status' => 200,
            'headers' => [],
            'body' => [
                'content' => [['type' => 'text', 'text' => $text]],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 20, 'output_tokens' => 8],
            ],
            'usage' => new MessagesUsage(20, 8, 0, 0, 'end_turn'),
        ];
    }
}
