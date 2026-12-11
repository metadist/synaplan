<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\AI\Messages\MessagesTranslatorInterface;
use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\AnalyzeImageTool;
use App\AI\Messages\Tools\GatewayOwnedDeps;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\GatewayToolLoop;
use App\AI\Messages\Tools\NativeToolRegistry;
use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\Entity\Approval;
use App\Entity\McpServerConfig;
use App\Entity\User;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpToolRegistry;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use App\Service\Tool\Execution\ToolLimits;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolSource;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A streamed gateway turn tells a client that asked what Synaplan runs
 * between two content blocks. A client that did not ask gets the stream it
 * got before the events existed, event for event.
 *
 * @phpstan-type Event array{event: string, data: array<string, mixed>}
 * @phpstan-type ToolUse array{id: string, name: string, input: array<string, mixed>}
 */
final class GatewayActivityStreamTest extends TestCase
{
    private const ANSWER = 'Node.js 24 is the current LTS: https://nodejs.org/en';

    /** What a client gets for one search and an answer, without the events. */
    private const PLAIN_SEARCH_TURN = [
        'message_start',
        'ping',
        'content_block_start',
        'content_block_delta',
        'content_block_stop',
        'message_delta',
        'message_stop',
    ];

    /**
     * What the last turn sent to the provider, one body per request.
     *
     * @var list<array<string, mixed>>
     */
    private array $sent = [];

    public function testAClientThatDidNotAskGetsTheStreamItAlwaysGot(): void
    {
        $unasked = $this->searchTurn(null);

        self::assertSame(self::PLAIN_SEARCH_TURN, array_column($unasked, 'event'));
        self::assertSame($unasked, $this->searchTurn(false), 'declining says the same as not asking');
        self::assertSame(['web_search'], $this->hiddenTools($unasked), 'the summary on the last delta stays');
    }

    public function testAClientThatAskedIsToldWhenASearchStartsAndHowItEnded(): void
    {
        $told = $this->searchTurn(true);

        self::assertSame([
            'message_start',
            'synaplan_activity',
            'ping',
            'synaplan_activity',
            'content_block_start',
            'content_block_delta',
            'content_block_stop',
            'message_delta',
            'message_stop',
        ], array_column($told, 'event'));
        self::assertSame([
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'start', 'detail' => 'current Node LTS'],
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'end', 'ok' => true],
        ], $this->activity($told));
        self::assertSame($this->searchTurn(null), $this->withoutActivity($told), 'the events are added, nothing else moves');
        self::assertSame(['web_search'], $this->hiddenTools($told));
    }

    public function testAPageThatCouldNotBeReadEndsNotOkAndOnlyItsHostIsNamed(): void
    {
        $fetch = $this->createStub(WebFetchTool::class);
        $fetch->method('execute')->willReturn([
            'text' => 'The page could not be read.',
            'isError' => true,
            'url' => 'https://docs.example.com/private/report',
        ]);

        $told = $this->streamTurn(
            $this->loop(webFetch: $fetch),
            $this->nativeSnapshot('web_fetch'),
            [[['id' => 'toolu_page', 'name' => 'web_fetch', 'input' => ['url' => 'https://user:pw@Docs.Example.com:8443/private/report?token=abc']]]],
            true,
        );

        self::assertSame([
            ['type' => 'synaplan_activity', 'tool' => 'web_fetch', 'phase' => 'start', 'detail' => 'docs.example.com'],
            ['type' => 'synaplan_activity', 'tool' => 'web_fetch', 'phase' => 'end', 'ok' => false],
        ], $this->activity($told));
    }

    public function testEveryCallOfARoundIsOpenedAndClosedInItsOrder(): void
    {
        $search = $this->createStub(WebSearchTool::class);
        $search->method('execute')->willReturn(['text' => 'Results', 'isError' => false, 'query' => 'q', 'resultCount' => 1]);
        $fetch = $this->createStub(WebFetchTool::class);
        $fetch->method('execute')->willReturn(['text' => 'Page', 'isError' => false, 'url' => 'https://nodejs.org/en']);

        $snapshot = $this->nativeSnapshot('web_search');
        $snapshot['dispatch']['web_fetch'] = ['kind' => GatewayToolCatalog::KIND_NATIVE, 'serverId' => 0, 'tool' => 'web_fetch', 'annotations' => ['readOnlyHint' => true]];

        $told = $this->streamTurn(
            $this->loop($search, $fetch),
            $snapshot,
            [
                [
                    ['id' => 'toolu_a', 'name' => 'web_search', 'input' => ['query' => 'node lts']],
                    ['id' => 'toolu_b', 'name' => 'web_fetch', 'input' => ['url' => 'https://nodejs.org/en']],
                ],
                [['id' => 'toolu_c', 'name' => 'web_search', 'input' => ['query' => 'node 24 end of life']]],
            ],
            true,
        );

        self::assertSame([
            ['web_search', 'start', 'node lts'],
            ['web_search', 'end', null],
            ['web_fetch', 'start', 'nodejs.org'],
            ['web_fetch', 'end', null],
            ['web_search', 'start', 'node 24 end of life'],
            ['web_search', 'end', null],
        ], array_map(
            static fn (array $data): array => [$data['tool'], $data['phase'], $data['detail'] ?? null],
            $this->activity($told),
        ));
    }

    public function testACallOfAConnectedServerIsOnlyCalledATool(): void
    {
        $server = new McpServerConfig();
        $server->setUserId(5)->setName('local')->setUrl('https://example.test/mcp')->setEnabled(true);
        (new \ReflectionProperty(McpServerConfig::class, 'id'))->setValue($server, 3);
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturn($server);
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willReturn(['content' => [['type' => 'text', 'text' => 'hit']], 'isError' => false]);

        $told = $this->streamTurn(
            $this->loop(servers: $servers, client: $client),
            $this->serverSnapshot(),
            [[['id' => 'toolu_s', 'name' => 'mcp__3__web_search', 'input' => ['query' => 'never shown', 'url' => 'https://example.com/']]]],
            true,
        );

        self::assertSame([
            ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'start'],
            ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'end', 'ok' => true],
        ], $this->activity($told));
        self::assertStringNotContainsString('never shown', (string) json_encode($told));
    }

    public function testACallThatIsNotRunStillEndsAndEndsNotOk(): void
    {
        // The server of the call is gone.
        $gone = $this->streamTurn(
            $this->loop(),
            $this->serverSnapshot(),
            [[['id' => 'toolu_s', 'name' => 'mcp__3__web_search', 'input' => ['query' => 'never shown']]]],
            true,
        );
        // The call is ours by its name, and the pinned catalog does not know it.
        $unknown = $this->streamTurn(
            $this->loop(),
            $this->serverSnapshot(),
            [[['id' => 'toolu_u', 'name' => 'mcp__3__left_the_catalog', 'input' => []]]],
            true,
        );
        // The account has no calls left.
        $limited = $this->streamTurn(
            $this->loop(allowed: false),
            $this->nativeSnapshot('web_search'),
            [[['id' => 'toolu_l', 'name' => 'web_search', 'input' => ['query' => 'current Node LTS']]]],
            true,
        );

        $closedNotOk = [
            ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'start'],
            ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'end', 'ok' => false],
        ];
        self::assertSame($closedNotOk, $this->activity($gone));
        self::assertSame($closedNotOk, $this->activity($unknown));
        self::assertSame([
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'start', 'detail' => 'current Node LTS'],
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'end', 'ok' => false],
        ], $this->activity($limited));
    }

    public function testACallThatWaitsForAnApprovalEndsNotOkAndTheModelIsToldOfTheRequest(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->expects(self::never())->method('execute');
        $approval = $this->createStub(Approval::class);
        $approval->method('getId')->willReturn(41);
        $call = [['id' => 'toolu_a', 'name' => 'web_search', 'input' => ['query' => 'current Node LTS']]];

        $told = $this->streamTurn(
            $this->loop($search, gate: $this->gate(PolicyOutcome::Approve, $approval)),
            $this->nativeSnapshot('web_search'),
            [$call],
            true,
        );
        $toldResult = $this->toolResults();

        self::assertSame([
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'start', 'detail' => 'current Node LTS'],
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'end', 'ok' => false],
        ], $this->activity($told));
        // The model is answered as before: a request was created, and that is no error.
        self::assertSame([
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_a', 'content' => 'requires approval; request #41 created'],
        ], $toldResult);

        $unasked = $this->streamTurn(
            $this->loop($search, gate: $this->gate(PolicyOutcome::Approve, $approval)),
            $this->nativeSnapshot('web_search'),
            [$call],
            null,
        );
        self::assertSame($toldResult, $this->toolResults(), 'asking for the events does not change what the model reads');
        self::assertSame($unasked, $this->withoutActivity($told));
    }

    public function testACallTheGateRefusesEndsNotOk(): void
    {
        $search = $this->createMock(WebSearchTool::class);
        $search->expects(self::never())->method('execute');

        $told = $this->streamTurn(
            $this->loop($search, gate: $this->gate(PolicyOutcome::Block, refusal: 'An administrator has turned this off.')),
            $this->nativeSnapshot('web_search'),
            [[['id' => 'toolu_r', 'name' => 'web_search', 'input' => ['query' => 'current Node LTS']]]],
            true,
        );

        self::assertSame([
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'start', 'detail' => 'current Node LTS'],
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'end', 'ok' => false],
        ], $this->activity($told));
        self::assertSame([
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_r', 'content' => 'An administrator has turned this off.', 'is_error' => true],
        ], $this->toolResults());
    }

    public function testACallPastTheLimitOfATurnIsAnnouncedAndEndsNotOk(): void
    {
        $server = new McpServerConfig();
        $server->setUserId(5)->setName('local')->setUrl('https://example.test/mcp')->setEnabled(true);
        (new \ReflectionProperty(McpServerConfig::class, 'id'))->setValue($server, 3);
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturn($server);
        $ran = 0;
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willReturnCallback(static function () use (&$ran): array {
            ++$ran;

            return ['content' => [['type' => 'text', 'text' => 'hit']], 'isError' => false];
        });

        $asked = ToolLimits::MAX_TOOLS_PER_TURN + 2;
        $round = [];
        for ($i = 0; $i < $asked; ++$i) {
            $round[] = ['id' => 'toolu_'.$i, 'name' => 'mcp__3__web_search', 'input' => ['query' => 'never shown']];
        }

        $told = $this->streamTurn($this->loop(servers: $servers, client: $client), $this->serverSnapshot(), [$round], true);

        self::assertSame(ToolLimits::MAX_TOOLS_PER_TURN, $ran, 'a call past the limit is not run');
        $activity = $this->activity($told);
        self::assertCount(2 * $asked, $activity);
        // The calls that ran come first, each opened and closed; the two that did not run follow.
        self::assertSame(
            array_merge(
                array_fill(0, ToolLimits::MAX_TOOLS_PER_TURN, true),
                [false, false],
            ),
            array_column(
                array_values(array_filter($activity, static fn (array $data): bool => 'end' === $data['phase'])),
                'ok',
            ),
        );
        foreach ($activity as $i => $data) {
            self::assertSame(0 === $i % 2 ? 'start' : 'end', $data['phase']);
            self::assertSame('tool', $data['tool']);
            self::assertArrayNotHasKey('detail', $data);
        }
    }

    public function testACallThatBreaksIsClosedBeforeTheTurnFails(): void
    {
        $rateLimits = $this->createStub(RateLimitService::class);
        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willThrowException(new \RuntimeException('the limit store is down'));
        $loop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createStub(McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createStub(McpClient::class),
                $this->createStub(McpServerConfigRepository::class),
                new NativeToolRegistry($this->createStub(WebSearchTool::class), $this->createStub(WebFetchTool::class)),
                $this->createStub(AnalyzeImageTool::class),
            ),
            $this->config(),
            $rateLimits,
            new NullLogger(),
        );

        $events = [];
        try {
            $this->streamTurn(
                $loop,
                $this->nativeSnapshot('web_search'),
                [[['id' => 'toolu_x', 'name' => 'web_search', 'input' => ['query' => 'current Node LTS']]]],
                true,
                $events,
            );
            self::fail('the failure of the call must not be swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame('the limit store is down', $e->getMessage());
        }

        self::assertSame([
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'start', 'detail' => 'current Node LTS'],
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'end', 'ok' => false],
        ], $this->activity($events));
    }

    /**
     * One web search, then the answer.
     *
     * @param bool|null $activity null leaves the argument out, the way every caller did before it existed
     *
     * @return list<Event>
     */
    private function searchTurn(?bool $activity): array
    {
        $search = $this->createStub(WebSearchTool::class);
        $search->method('execute')->willReturn([
            'text' => "Web Search Results for: \"current Node LTS\"\n\n[1] https://nodejs.org/en",
            'isError' => false,
            'query' => 'current Node LTS',
            'resultCount' => 1,
        ]);

        return $this->streamTurn(
            $this->loop($search),
            $this->nativeSnapshot('web_search'),
            [[['id' => 'toolu_search', 'name' => 'web_search', 'input' => ['query' => 'current Node LTS']]]],
            $activity,
        );
    }

    /**
     * Run a streamed turn: one provider answer per entry of `$rounds` that
     * asks for these calls, then the text answer.
     *
     * @param array<string, mixed> $snapshot
     * @param list<list<ToolUse>>  $rounds
     * @param list<Event>          $events   what reached the client, also when the run throws
     *
     * @return list<Event>
     */
    private function streamTurn(GatewayToolLoop $loop, array $snapshot, array $rounds, ?bool $activity, array &$events = []): array
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(5);

        $calls = 0;
        $this->sent = [];
        $translator = $this->createStub(MessagesTranslatorInterface::class);
        $translator->method('stream')->willReturnCallback(
            function (array $body, array $context, callable $emit) use (&$calls, $rounds): MessagesUsage {
                $this->sent[] = $body;
                $round = $rounds[$calls] ?? null;
                ++$calls;
                if (null !== $round) {
                    $this->emitToolTurn($emit, $round);

                    return new MessagesUsage(8, 4, 0, 0, 'tool_use');
                }
                $this->emitAnswer($emit);

                return new MessagesUsage(20, 8, 0, 0, 'end_turn');
            },
        );

        $events = [];
        $emit = static function (string|array $chunk) use (&$events): void {
            self::assertIsArray($chunk);
            $events[] = $chunk;
        };
        $arguments = [
            [
                'model' => 'groq:openai/gpt-oss-120b:chat',
                'max_tokens' => 256,
                'messages' => [['role' => 'user', 'content' => 'Which Node.js is the current LTS?']],
                'stream' => true,
            ],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
            $emit,
        ];
        if (null === $activity) {
            $loop->runStream(...$arguments);
        } else {
            $loop->runStream(...$arguments, activity: $activity);
        }

        self::assertSame(\count($rounds) + 1, $calls);

        return $events;
    }

    private function loop(
        ?WebSearchTool $webSearch = null,
        ?WebFetchTool $webFetch = null,
        ?McpServerConfigRepository $servers = null,
        ?McpClient $client = null,
        bool $allowed = true,
        ?ToolExecutionGate $gate = null,
    ): GatewayToolLoop {
        $rateLimits = $this->createStub(RateLimitService::class);
        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => $allowed, 'remaining' => 10, 'limit' => 100]);

        return new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createStub(McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $client ?? $this->createStub(McpClient::class),
                $servers ?? $this->createStub(McpServerConfigRepository::class),
                new NativeToolRegistry(
                    $webSearch ?? $this->createStub(WebSearchTool::class),
                    $webFetch ?? $this->createStub(WebFetchTool::class),
                ),
                $this->createStub(AnalyzeImageTool::class),
                $gate,
            ),
            $this->config(),
            $rateLimits,
            new NullLogger(),
        );
    }

    /**
     * A gate that answers every call the same way.
     */
    private function gate(PolicyOutcome $outcome, ?Approval $approval = null, ?string $refusal = null): ToolExecutionGate
    {
        $gate = $this->createStub(ToolExecutionGate::class);
        $gate->method('inspect')->willReturn([
            'outcome' => $outcome,
            'descriptor' => new ToolDescriptor('web_search', 'web_search', '', [], SideEffect::Read, ToolSource::Builtin, 5),
            'approval' => $approval,
            'refusal' => $refusal,
        ]);

        return $gate;
    }

    /**
     * The tool results the model was given after the first round.
     *
     * @return list<array<string, mixed>>
     */
    private function toolResults(): array
    {
        $messages = $this->sent[1]['messages'] ?? [];
        self::assertIsArray($messages);
        $last = end($messages);
        self::assertIsArray($last);
        self::assertSame('user', $last['role'] ?? null);
        $content = $last['content'] ?? null;
        self::assertIsArray($content);

        return array_values(array_filter(
            $content,
            static fn (mixed $block): bool => \is_array($block) && 'tool_result' === ($block['type'] ?? null),
        ));
    }

    private function config(): MessagesGatewayConfig
    {
        $config = $this->createStub(MessagesGatewayConfig::class);
        $config->method('mcpMaxIterations')->willReturn(8);
        $config->method('webSearchMaxRounds')->willReturn(4);
        $config->method('webFetchMaxPerTurn')->willReturn(3);

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function nativeSnapshot(string $tool): array
    {
        return [
            'tools' => [['name' => $tool, 'description' => 'One of Synaplan\'s own tools', 'input_schema' => ['type' => 'object']]],
            'dispatch' => [
                $tool => ['kind' => GatewayToolCatalog::KIND_NATIVE, 'serverId' => 0, 'tool' => $tool, 'annotations' => ['readOnlyHint' => true]],
            ],
            'web_search' => 'web_search' === $tool ? GatewayToolCatalog::WEB_SEARCH_SYNAPLAN : GatewayToolCatalog::WEB_SEARCH_NONE,
        ];
    }

    /**
     * A tool of a connected server that is called like Synaplan's search.
     *
     * @return array<string, mixed>
     */
    private function serverSnapshot(): array
    {
        return [
            'tools' => [['name' => 'mcp__3__web_search', 'description' => 'Search of a connected server', 'input_schema' => ['type' => 'object']]],
            'dispatch' => [
                'mcp__3__web_search' => ['kind' => GatewayToolCatalog::KIND_MCP, 'serverId' => 3, 'tool' => 'web_search', 'annotations' => ['readOnlyHint' => true]],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
        ];
    }

    /**
     * @param list<Event> $events
     *
     * @return list<array<string, mixed>>
     */
    private function activity(array $events): array
    {
        return array_column(
            array_filter($events, static fn (array $event): bool => 'synaplan_activity' === $event['event']),
            'data',
        );
    }

    /**
     * @param list<Event> $events
     *
     * @return list<Event>
     */
    private function withoutActivity(array $events): array
    {
        return array_values(array_filter($events, static fn (array $event): bool => 'synaplan_activity' !== $event['event']));
    }

    /**
     * @param list<Event> $events
     *
     * @return list<string>
     */
    private function hiddenTools(array $events): array
    {
        $tools = [];
        foreach ($events as $event) {
            $listed = $event['data']['delta']['synaplan_server_tools'] ?? null;
            if (\is_array($listed)) {
                $tools = array_values($listed);
            }
        }

        return $tools;
    }

    /**
     * @param callable(string|Event): void $emit
     * @param list<ToolUse>                $tools
     */
    private function emitToolTurn(callable $emit, array $tools): void
    {
        $emit(['event' => 'message_start', 'data' => [
            'type' => 'message_start',
            'message' => ['id' => 'msg_tools', 'type' => 'message', 'role' => 'assistant', 'usage' => ['input_tokens' => 8, 'output_tokens' => 0]],
        ]]);
        foreach ($tools as $index => $tool) {
            $emit(['event' => 'content_block_start', 'data' => [
                'type' => 'content_block_start',
                'index' => $index,
                'content_block' => ['type' => 'tool_use', 'id' => $tool['id'], 'name' => $tool['name'], 'input' => []],
            ]]);
            $emit(['event' => 'content_block_delta', 'data' => [
                'type' => 'content_block_delta',
                'index' => $index,
                'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode((object) $tool['input'], \JSON_THROW_ON_ERROR)],
            ]]);
            $emit(['event' => 'content_block_stop', 'data' => ['type' => 'content_block_stop', 'index' => $index]]);
        }
        $emit(['event' => 'message_delta', 'data' => [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'tool_use'],
            'usage' => ['output_tokens' => 4],
        ]]);
        $emit(['event' => 'message_stop', 'data' => ['type' => 'message_stop']]);
    }

    /**
     * @param callable(string|Event): void $emit
     */
    private function emitAnswer(callable $emit): void
    {
        $emit(['event' => 'message_start', 'data' => [
            'type' => 'message_start',
            'message' => ['id' => 'msg_answer', 'type' => 'message', 'role' => 'assistant', 'usage' => ['input_tokens' => 20, 'output_tokens' => 0]],
        ]]);
        $emit(['event' => 'content_block_start', 'data' => [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'text', 'text' => ''],
        ]]);
        $emit(['event' => 'content_block_delta', 'data' => [
            'type' => 'content_block_delta',
            'index' => 0,
            'delta' => ['type' => 'text_delta', 'text' => self::ANSWER],
        ]]);
        $emit(['event' => 'content_block_stop', 'data' => ['type' => 'content_block_stop', 'index' => 0]]);
        $emit(['event' => 'message_delta', 'data' => [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'end_turn'],
            'usage' => ['output_tokens' => 8],
        ]]);
        $emit(['event' => 'message_stop', 'data' => ['type' => 'message_stop']]);
    }
}
