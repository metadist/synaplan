<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\PromptMeta;
use App\Repository\ConfigRepository;
use App\Repository\McpServerConfigRepository;
use App\Repository\PromptMetaRepository;
use App\Repository\PromptRepository;
use App\Service\Mcp\AtlassianToolArguments;
use App\Service\Mcp\McpArgumentCheck;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpFetchArguments;
use App\Service\Mcp\McpToolPrompt;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Notion\NotionFetchArguments;
use App\Service\Mcp\Notion\NotionImageAttach;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Recovery\ToolCallRecovery;
use App\Service\Multitask\Execution\Runner\McpFetchRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Prompt\PromptService;
use App\Service\Runtime\RuntimeProfile;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * `mcp_fetch` node contract (plan 09 §3.2, locked Option A): the full gate
 * chain (flags → topic entitlement → ownership → tool existence → pull-only),
 * grounded result formatting, and the dynamic planner sub-catalog.
 */
final class McpFetchRunnerTest extends TestCase
{
    private const USER_ID = 7;

    /** @var array<string, mixed>|null */
    private ?array $lastCallArguments = null;

    /** @var list<array<string, mixed>> */
    private array $serverTools = [
        ['name' => 'search_customers', 'description' => 'Find CRM customers', 'inputSchema' => ['properties' => ['query' => ['type' => 'string'], 'limit' => ['type' => 'integer']], 'required' => ['query']], 'annotations' => []],
        ['name' => 'delete_customer', 'description' => 'Remove a customer', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => false]],
    ];

    private function server(bool $enabled = true): McpServerConfig
    {
        $server = new McpServerConfig();
        $server->setUserId(self::USER_ID)->setName('Company CRM')->setUrl('https://8.8.8.8/mcp')->setEnabled($enabled);
        (new \ReflectionProperty($server, 'id'))->setValue($server, 3);

        return $server;
    }

    /**
     * @param array<string, string> $flags         BCONFIG values by "GROUP.SETTING"
     * @param array<string, string> $topicMetaRows BPROMPTMETA key => value for the resolved topic
     */
    private function runner(
        array $flags = ['MCP.CLIENT_ENABLED' => '1', 'MULTITASK.MCP_FETCH_ENABLED' => '1'],
        array $topicMetaRows = ['tool_mcp' => '1'],
        ?McpServerConfig $server = null,
        string $callToolResultText = 'Customer: Acme GmbH, last order #42.',
        bool $toolIsError = false,
        ?LoggerInterface $logger = null,
        int $httpStatus = 200,
        ?TaskPlanStore $plans = null,
        ?array $structured = null,
        ?array $rpcError = null,
    ): McpFetchRunner {
        $configRepo = $this->createMock(ConfigRepository::class);
        $configRepo->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => $flags["{$group}.{$setting}"] ?? null,
        );

        $httpFactory = function (string $method, string $url, array $options) use ($callToolResultText, $toolIsError, $httpStatus, $structured, $rpcError): MockResponse {
            if ('GET' === $method) {
                return new MockResponse("\x89PNG\r\n\x1a\n", [
                    'http_code' => 200,
                    'response_headers' => ['content-type' => 'image/png', 'content-length' => '8'],
                ]);
            }
            $body = json_decode((string) ($options['body'] ?? ''), true);
            $rpcMethod = is_array($body) ? ($body['method'] ?? '') : '';
            $toolName = is_array($body['params'] ?? null) ? (string) ($body['params']['name'] ?? '') : '';
            $text = match ($toolName) {
                'notion-fetch' => '<image source="notion-file-block://a/b?name=shot.png" />',
                'notion-get-file-download-urls' => '{"files":[{"url":"https://8.8.8.8/shot.png"}]}',
                default => $callToolResultText,
            };

            if ('tools/call' === $rpcMethod && is_array($body['params']['arguments'] ?? null)) {
                $this->lastCallArguments = $body['params']['arguments'];
            }
            if ('tools/call' === $rpcMethod && null !== $rpcError) {
                return new MockResponse(
                    (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => $rpcError]),
                    ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']],
                );
            }

            $result = match ($rpcMethod) {
                'tools/list' => ['tools' => $this->serverTools],
                'tools/call' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $toolIsError] + (null === $structured ? [] : ['structuredContent' => $structured]),
                default => [],
            };

            return new MockResponse(
                (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]),
                ['http_code' => 'tools/call' === $rpcMethod ? $httpStatus : 200, 'response_headers' => ['content-type' => 'application/json']],
            );
        };

        $clientConfig = new McpClientConfig($configRepo);
        $http = new MockHttpClient($httpFactory);
        $client = new McpClient(
            $http,
            new SsrfGuard(),
            new EncryptionService('test-secret', new NullLogger()),
            $clientConfig,
            new NullLogger(),
        );

        $servers = $this->createMock(McpServerConfigRepository::class);
        $resolved = $server ?? $this->server();
        $servers->method('findByIdAndUser')->willReturnCallback(
            static fn (int $id, int $userId): ?McpServerConfig => 3 === $id && self::USER_ID === $userId ? $resolved : null,
        );
        $servers->method('findEnabledByUser')->willReturn([$resolved]);

        return new McpFetchRunner(
            $client,
            new McpToolRegistry($client, $servers, new ArrayAdapter(), new NullLogger()),
            $servers,
            $clientConfig,
            new MultitaskRoutingConfig($configRepo),
            $this->promptService($topicMetaRows),
            $logger ?? new NullLogger(),
            new McpFetchArguments(new AtlassianToolArguments($client, new NullLogger()), new NotionFetchArguments(new NullLogger())),
            new NotionImageAttach($client, new SsrfGuard(), new NullLogger()),
            $plans,
        );
    }

    /**
     * @param array<string, string> $metaRows
     */
    private function promptService(array $metaRows): PromptService
    {
        $prompt = $this->createMock(Prompt::class);
        $prompt->method('getId')->willReturn(99);
        $prompts = $this->createMock(PromptRepository::class);
        $prompts->method('findByTopicAndUser')->willReturn($prompt);

        $metaEntities = [];
        foreach ($metaRows as $key => $value) {
            $meta = $this->createMock(PromptMeta::class);
            $meta->method('getMetaKey')->willReturn($key);
            $meta->method('getMetaValue')->willReturn($value);
            $metaEntities[] = $meta;
        }
        $metaRepo = $this->createMock(PromptMetaRepository::class);
        $metaRepo->method('findBy')->willReturn($metaEntities);

        return new PromptService($prompts, $metaRepo, $this->createMock(EntityManagerInterface::class), new NullLogger());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function context(string $text = 'Look up Acme GmbH in our CRM', string $language = 'en', ?RuntimeProfile $profile = null, array $options = []): NodeContext
    {
        $message = $this->createMock(Message::class);
        $message->method('getText')->willReturn($text);
        $message->method('getUserId')->willReturn(self::USER_ID);
        $message->method('getFiles')->willReturn(new ArrayCollection([]));
        $message->method('getFileText')->willReturn('');

        $message->method('getLanguage')->willReturn($language);

        return new NodeContext($message, [], self::USER_ID, ['topic' => 'general', 'language' => $language] + (null !== $profile ? ['runtime_profile' => $profile] : []), $options);
    }

    private function node(string $tool = 'search_customers', int $serverId = 3): TaskNode
    {
        return new TaskNode('n1', Capability::McpFetch, [], ['arguments' => ['query' => 'Acme GmbH']], [
            'server_id' => $serverId,
            'tool' => $tool,
        ]);
    }

    public function testPullsDataAndReturnsGroundedText(): void
    {
        $result = $this->runner()->run($this->node(), $this->context());

        self::assertTrue($result->isSuccessful());
        self::assertStringContainsString('Acme GmbH, last order #42', (string) $result->text);
        self::assertSame('Company CRM · search_customers', $result->metadata['query']);
        self::assertSame(3, $result->metadata['mcp']['server_id']);
        self::assertSame([
            'server' => 'Company CRM',
            'tool' => 'search_customers',
            'arguments' => ['query' => 'Acme GmbH'],
        ], $result->metadata['trace_input']);
    }

    public function testEmptyOptionalArgumentsAreNotSent(): void
    {
        $this->serverTools = [[
            'name' => 'notion-search',
            'description' => 'Search Notion',
            'inputSchema' => [
                'properties' => [
                    'query' => ['type' => 'string'],
                    'query_type' => ['type' => 'string', 'enum' => ['internal', 'user']],
                    'filters' => ['type' => 'object'],
                ],
                'required' => ['query'],
            ],
            'annotations' => [],
        ]];
        $node = new TaskNode('n1', Capability::McpFetch, [], [
            'arguments' => ['query' => 'Bild', 'query_type' => '', 'filters' => []],
        ], ['server_id' => 3, 'tool' => 'notion-search']);

        $result = $this->runner()->run($node, $this->context());

        self::assertTrue($result->isSuccessful(), (string) $result->error);
        self::assertSame(['query' => 'Bild'], $this->lastCallArguments);
    }

    public function testAnImageFromNotionIsLinkedNotStored(): void
    {
        $this->serverTools = [[
            'name' => 'notion-get-file-download-urls',
            'description' => 'Download a Notion file',
            'inputSchema' => ['properties' => ['references' => ['type' => 'array']], 'required' => ['references']],
            'annotations' => ['readOnlyHint' => true],
        ]];
        $server = $this->server();
        $server->setName('Notion')->setUrl('https://mcp.notion.com/mcp');
        $node = new TaskNode('n2', Capability::McpFetch, [], [
            'arguments' => ['pages' => '{"results":[{"id":"p1","title":"Synaplan","type":"page"}]}'],
        ], ['server_id' => 3, 'tool' => 'notion-get-file-download-urls']);

        $result = $this->runner(server: $server)->run($node, $this->context(language: 'de'));

        self::assertTrue($result->isSuccessful(), (string) $result->error);
        self::assertSame('shot.png', $result->files[0]['name'] ?? null);
        self::assertSame('https://8.8.8.8/shot.png', $result->files[0]['path'] ?? null);
        self::assertArrayNotHasKey('local_path', $result->files[0]);
        self::assertStringContainsString('nicht in deinen Dateien gespeichert', (string) $result->text);
    }

    public function testDisabledFlagsFailTheNode(): void
    {
        $result = $this->runner(flags: [])->run($this->node(), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertFalse($result->isReportableFailure());
        self::assertStringContainsString('disabled', (string) $result->error);
    }

    public function testTopicWithoutToolMcpIsRefused(): void
    {
        $result = $this->runner(topicMetaRows: [])->run($this->node(), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('not allowed', (string) $result->error);
    }

    /** The agent's tool settings decide for a turn that carries its profile (#4135). */
    public function testAnAgentThatNamesTheServerMayReadThereWhateverThePromptSays(): void
    {
        $profile = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [3]], null, null, []);

        $result = $this->runner(topicMetaRows: [])->run($this->node(), $this->context(profile: $profile));

        self::assertTrue($result->isSuccessful(), (string) $result->error);
    }

    public function testAnAgentThatNamesAnotherServerIsRefusedAlthoughThePromptAllowsEveryServer(): void
    {
        $profile = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [4]], null, null, []);

        $result = $this->runner()->run($this->node(), $this->context(profile: $profile));

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('not allowed', (string) $result->error);
    }

    /**
     * A turn can carry the agent's profile in its options alone. The planner
     * offers the agent's servers from there, so the run is judged from there.
     */
    public function testAProfileInTheOptionsOfTheTurnDecidesAsWell(): void
    {
        $named = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [3]], null, null, []);
        $other = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [4]], null, null, []);

        $read = $this->runner(topicMetaRows: [])->run($this->node(), $this->context(options: ['runtime_profile' => $named]));
        $refused = $this->runner()->run($this->node(), $this->context(options: ['runtime_profile' => $other]));

        self::assertTrue($read->isSuccessful(), (string) $read->error);
        self::assertFalse($refused->isSuccessful());
        self::assertStringContainsString('not allowed', (string) $refused->error);
    }

    public function testTheToolsOfAnAgentsServerAreOfferedToThePlanner(): void
    {
        $profile = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [3]], null, null, []);
        $descriptor = $this->runner()->describe()[0];
        self::assertNotNull($descriptor->dynamicNote);

        $note = ($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => [], 'runtime_profile' => $profile]);
        self::assertIsString($note, 'No tool is offered although the agent has the server turned on.');
        self::assertStringContainsString('server_id 3', $note);

        $other = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [4]], null, null, []);
        self::assertNull(($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true], 'runtime_profile' => $other]), 'A server the agent does not name was offered.');
    }

    public function testTopicServerAllowlistIsEnforced(): void
    {
        $result = $this->runner(topicMetaRows: ['tool_mcp' => '1', 'mcp_servers' => '55,56'])
            ->run($this->node(), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('not allowed', (string) $result->error);
    }

    public function testHallucinatedToolIsRefused(): void
    {
        $result = $this->runner()->run($this->node(tool: 'made_up_tool'), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertFalse($result->isReportableFailure());
        self::assertStringContainsString('does not exist', (string) $result->error);
    }

    public function testSelfDeclaredMutatingToolIsRefusedPullOnly(): void
    {
        $result = $this->runner()->run($this->node(tool: 'delete_customer'), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('read-only', (string) $result->error);
    }

    public function testAnAdditiveWriteIsNoRead(): void
    {
        $this->serverTools[] = ['name' => 'tag_customer', 'description' => 'Add a tag to a customer', 'inputSchema' => ['type' => 'object', 'properties' => ['tag' => ['type' => 'string']]], 'annotations' => ['destructiveHint' => false]];

        $result = $this->runner()->run($this->node(tool: 'tag_customer'), $this->context());
        $note = ($this->runner()->describe()[0]->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true]]);

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('read-only', (string) $result->error);
        self::assertIsString($note);
        self::assertStringNotContainsString('tag_customer', $note, 'a tool that writes, if only by adding, is offered to the write step');
    }

    public function testForeignOrUnknownServerIsInvisible(): void
    {
        $result = $this->runner()->run($this->node(serverId: 999), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('not available', (string) $result->error);
    }

    public function testDynamicSubCatalogRendersOnlyForEntitledTopicsAndReadSafeTools(): void
    {
        $runner = $this->runner();
        $descriptor = $runner->describe()[0];
        self::assertNotNull($descriptor->dynamicNote);
        self::assertTrue($descriptor->requiresDynamicNote);

        // Entitled topic → sub-catalog with the read-safe tool only.
        $note = ($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true]]);
        self::assertIsString($note);
        self::assertStringContainsString('server_id 3 "Company CRM"', $note);
        self::assertStringContainsString('search_customers(query: string; optional: limit: integer)', $note);
        self::assertStringNotContainsString('delete_customer', $note, 'mutating tools must not be offered to the planner');

        // Topic without tool_mcp → the block stays invisible.
        self::assertNull(($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => []]));

        // Allowlist excluding this server → invisible.
        self::assertNull(($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true, 'mcp_servers' => '55']]));
    }

    public function testABlockedToolIsNamedToThePlannerAsBlockedNotOffered(): void
    {
        $server = $this->server();
        $server->setToolPolicy('{"tools":{"search_customers":"block"}}');
        $descriptor = $this->runner(server: $server)->describe()[0];

        $note = ($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true]]);

        self::assertIsString($note);
        self::assertStringNotContainsString('search_customers(', $note, 'a blocked tool is never offered');
        self::assertStringContainsString('blocked by the owner, never plan these: search_customers', $note);
        self::assertStringContainsString('Permissions', $note);
    }

    public function testToolErrorIsAReportableFailureAndIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'McpFetchRunner: tool reported an error',
            self::callback(static function (array $context): bool {
                return 3 === $context['server_id']
                    && 'search_customers' === $context['tool']
                    && str_contains((string) $context['error'], 'NotFound');
            }),
        );

        $result = $this->runner(
            callToolResultText: 'NotFound: bucket does-not-exist-123',
            toolIsError: true,
            logger: $logger,
        )->run($this->node(), $this->context());

        self::assertTrue($result->isReportableFailure());
        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('NotFound: bucket does-not-exist-123', (string) $result->error);
        self::assertStringContainsString('Company CRM', (string) $result->error);
        self::assertSame('Company CRM · search_customers', $result->metadata['query']);
        self::assertSame(3, $result->metadata['mcp']['server_id']);
        self::assertSame('search_customers', $result->metadata['mcp']['tool']);
    }

    public function testEmptyToolErrorStillNamesTheServer(): void
    {
        $result = $this->runner(callToolResultText: '   ', toolIsError: true)
            ->run($this->node(), $this->context());

        self::assertTrue($result->isReportableFailure());
        self::assertSame('Company CRM reported an error and gave no details.', $result->error);
    }

    public function testRequestFailureDoesNotClaimTheServerReportedAnError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'McpFetchRunner: tool request failed',
            self::callback(static function (array $context): bool {
                return 3 === $context['server_id']
                    && 'search_customers' === $context['tool']
                    && 503 === $context['status'];
            }),
        );

        $result = $this->runner(httpStatus: 503, logger: $logger)->run($this->node(), $this->context());

        self::assertTrue($result->isReportableFailure());
        self::assertStringContainsString('could not be reached', (string) $result->error);
        self::assertStringNotContainsString('reported an error', (string) $result->error);
    }

    public function testJiraIssueCallReceivesTheSiteFromThePastedLink(): void
    {
        $server = $this->server();
        $server->setUrl('https://mcp.atlassian.com/v2/mcp');
        $this->serverTools = [[
            'name' => 'getJiraIssue',
            'description' => 'Get one issue',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'cloudId' => ['type' => 'string'],
                    'issueIdOrKey' => ['type' => 'string'],
                    'view' => ['type' => 'string', 'enum' => ['compact', 'evidence', 'full']],
                ],
                'required' => ['cloudId', 'issueIdOrKey'],
            ],
            'annotations' => ['readOnlyHint' => true],
        ]];

        $result = $this->runner(server: $server)->run(
            new TaskNode('n1', Capability::McpFetch, [], ['arguments' => ['issueIdOrKey' => 'IN1-1']], [
                'server_id' => 3,
                'tool' => 'getJiraIssue',
            ]),
            $this->context('Was steht hier? https://deskfiler.atlassian.net/browse/IN1-1?atlOrigin=ignored'),
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame('https://deskfiler.atlassian.net', $this->lastCallArguments['cloudId'] ?? null);
        self::assertSame('IN1-1', $this->lastCallArguments['issueIdOrKey'] ?? null);
        self::assertSame('full', $this->lastCallArguments['view'] ?? null);
    }

    public function testNotionFetchKeepsOnePageIdWhenThePlanPastesTheSearchResult(): void
    {
        $server = $this->server();
        $server->setUrl('https://mcp.notion.com/mcp')->setName('Notion');
        $this->serverTools = [[
            'name' => 'notion-fetch',
            'description' => 'Fetch a page',
            'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']],
            'annotations' => ['readOnlyHint' => true],
        ]];
        $blob = (string) json_encode([
            'type' => 'workspace_search',
            'results' => [
                [
                    'id' => '39797ad6-0eb3-806d-b59e-ef7653838664',
                    'title' => 'Metadist GmbH',
                    'url' => 'https://app.notion.com/p/39797ad60eb3806db59eef7653838664',
                    'type' => 'page',
                ],
                [
                    'id' => '3fb97ad6-0eb3-81d3-96a3-f62d469c8531',
                    'title' => 'Knowledge Base',
                    'type' => 'page',
                ],
            ],
        ]);

        $result = $this->runner(server: $server)->run(
            new TaskNode('n2', Capability::McpFetch, [], ['arguments' => ['id' => $blob]], [
                'server_id' => 3,
                'tool' => 'notion-fetch',
            ]),
            $this->context('Fasse die Seite Metadist GmbH zusammen'),
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame('39797ad6-0eb3-806d-b59e-ef7653838664', $this->lastCallArguments['id'] ?? null);
    }

    public function testEmptyJsonIsASuccessfulResult(): void
    {
        $result = $this->runner(callToolResultText: '{"results":[],"type":"workspace_search"}')->run($this->node(), $this->context());

        self::assertTrue($result->isSuccessful());
        self::assertStringContainsString('"results":[]', (string) $result->text);
    }

    public function testEmptyContentStillReachesTheAnswer(): void
    {
        $result = $this->runner(callToolResultText: '   ')->run($this->node(), $this->context());

        self::assertTrue($result->isReportableFailure());
        self::assertStringContainsString('returned no content', (string) $result->error);
    }

    public function testTheStructuredResultReachesTheAnswerWhenTheTextIsOnlyASummary(): void
    {
        $structured = ['hits' => [['path' => 'Music/Rammstein/RAMMSTEIN/01 - DEUTSCHLAND.mp3', 'audio' => ['artist' => 'Rammstein', 'duration' => 322000]]]];

        $result = $this->runner(callToolResultText: 'Test User: Music/Rammstein/RAMMSTEIN/01 - DEUTSCHLAND.mp3', structured: $structured)
            ->run($this->node(), $this->context());

        self::assertTrue($result->isSuccessful());
        self::assertSame(
            "Test User: Music/Rammstein/RAMMSTEIN/01 - DEUTSCHLAND.mp3\n\nStructured result:\n".json_encode($structured, \JSON_UNESCAPED_SLASHES),
            $result->text,
        );
    }

    public function testAStructuredResultTheTextAlreadyHoldsIsNotRepeated(): void
    {
        $structured = ['results' => [['title' => 'Acme GmbH']]];

        $result = $this->runner(callToolResultText: (string) json_encode($structured), structured: $structured)
            ->run($this->node(), $this->context());

        self::assertSame('{"results":[{"title":"Acme GmbH"}]}', $result->text);
    }

    public function testARefusedCallCarriesWhatTheCorrectionNeeds(): void
    {
        $result = $this->runner(callToolResultText: 'metric aggregation needs a numeric field', toolIsError: true)
            ->run($this->node(), $this->context());

        self::assertTrue($result->isReportableFailure());
        self::assertSame([
            'arguments' => ['query' => 'Acme GmbH'],
            'error' => 'metric aggregation needs a numeric field',
            'problems' => [],
        ], $result->metadata[ToolCallRecovery::META]);
    }

    public function testArgumentsRefusedAsAProtocolErrorCanBeCorrectedToo(): void
    {
        $refused = $this->runner(rpcError: ['code' => -32602, 'message' => 'Invalid params', 'data' => 'limit must be at most 100'])
            ->run($this->node(), $this->context());

        self::assertTrue($refused->isReportableFailure());
        self::assertSame('Company CRM reported an error: Invalid params: limit must be at most 100', $refused->error);
        self::assertSame('Invalid params: limit must be at most 100', $refused->metadata[ToolCallRecovery::META]['error']);

        $broken = $this->runner(rpcError: ['code' => -32603, 'message' => 'Internal error'])->run($this->node(), $this->context());
        self::assertStringContainsString('could not be reached', (string) $broken->error);
        self::assertArrayNotHasKey(ToolCallRecovery::META, $broken->metadata, 'a broken server is not a call to correct');
    }

    public function testAnAnswerToInventedFieldsIsMarkedForACorrection(): void
    {
        $this->serverTools[0]['inputSchema']['additionalProperties'] = false;
        $node = new TaskNode('n1', Capability::McpFetch, [], ['arguments' => ['query' => 'Acme GmbH', 'fieldMetric' => 'sum']], [
            'server_id' => 3,
            'tool' => 'search_customers',
        ]);

        $result = $this->runner()->run($node, $this->context());

        self::assertTrue($result->isSuccessful());
        self::assertSame(['query' => 'Acme GmbH', 'fieldMetric' => 'sum'], $result->metadata[ToolCallRecovery::META]['arguments']);
        self::assertSame(
            [['kind' => McpArgumentCheck::UNKNOWN_FIELD, 'text' => 'fieldMetric is not a field of the arguments, its fields are query, limit']],
            $result->metadata[ToolCallRecovery::META]['problems'],
        );
        self::assertArrayNotHasKey(ToolCallRecovery::META, $this->runner()->run($this->node(), $this->context())->metadata);
    }

    public function testAToolAddedSinceTheListWasKeptIsFound(): void
    {
        $runner = $this->runner();
        $descriptor = $runner->describe()[0];
        ($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true]]);
        $this->serverTools[] = ['name' => 'get_invoice', 'description' => 'One invoice', 'inputSchema' => ['properties' => ['id' => ['type' => 'string']]], 'annotations' => []];

        $result = $runner->run(new TaskNode('n1', Capability::McpFetch, [], ['arguments' => ['id' => '42']], ['server_id' => 3, 'tool' => 'get_invoice']), $this->context());

        self::assertTrue($result->isSuccessful(), (string) $result->error);
        self::assertSame(['id' => '42'], $this->lastCallArguments);
    }

    public function testTheConnectionTheMessageNamesComesWithItsSchemas(): void
    {
        $descriptor = $this->runner()->describe()[0];

        $named = ($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true], 'message_text' => 'Look up Acme in Company CRM']);
        $other = ($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true], 'message_text' => 'Look up Acme']);

        self::assertIsString($named);
        self::assertStringContainsString('(the message names this connection: plan a fresh mcp_fetch of it for what it asks about, even when the thread seems to hold the answer; never only chat, never web_search)', $named);
        self::assertStringContainsString('search_customers — Find CRM customers', $named);
        self::assertStringContainsString('arguments, as JSON of this schema: {"properties":{"query":{"type":"string"},"limit":{"type":"integer"}},"required":["query"]}', $named);
        self::assertIsString($other);
        self::assertStringNotContainsString('names this connection', $other);
        self::assertStringContainsString('search_customers(query: string; optional: limit: integer)', $other);
    }

    public function testAFollowUpReadsTheCallsThatAnsweredThePreviousTurn(): void
    {
        $plans = $this->createMock(TaskPlanStore::class);
        $plans->expects(self::once())->method('previousConnectionReads')->with(31, 512)->willReturn([
            ['serverId' => 3, 'tool' => 'search_customers', 'input' => '{"arguments":{"query":"Acme GmbH"}}'],
            ['serverId' => 44, 'tool' => 'search_customers', 'input' => '{"arguments":{"query":"Old"}}'],
        ]);
        $message = $this->createMock(Message::class);
        $message->method('getChatId')->willReturn(31);
        $message->method('getId')->willReturn(512);
        $message->method('getText')->willReturn('And the one before?');
        $descriptor = $this->runner(plans: $plans)->describe()[0];

        $note = ($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true], 'message_text' => 'And the one before?', 'message' => $message]);

        self::assertIsString($note);
        self::assertStringStartsWith("  Available connections for this user:\n    This message follows a turn that read a connection. These calls answered it:\n      - server_id 3 tool search_customers with {\"arguments\":{\"query\":\"Acme GmbH\"}}\n", $note);
        self::assertStringContainsString('plan mcp_fetch with one of these calls: keep its arguments and change only what the message asks for.', $note);
        self::assertStringNotContainsString('Old', $note, 'a connection that is no longer offered is left out');
        self::assertStringContainsString('search_customers — Find CRM customers', $note, 'the connection of the previous turn comes with its schemas');
    }

    /**
     * The incident behind #3392: the planner saw six argument names and 140
     * characters of each description, so it could not ask OpenCloud's search
     * for what the search offers. Every read tool of OpenCloud's own tool list
     * reaches the planner with each argument and its whole description (each
     * is under the description cap), and with its full schema when the
     * message names the connection.
     */
    public function testThePlannerReadsEveryArgumentOfARealServersTools(): void
    {
        $listed = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/Fixtures/mcp-apps/opencloud-mcp-tools-list-text.json'), true);
        $this->serverTools = $listed['result']['tools'];
        $reads = array_filter($this->serverTools, static fn (array $tool): bool => true === ($tool['annotations']['readOnlyHint'] ?? null));
        self::assertGreaterThanOrEqual(3, count($reads));
        $descriptor = $this->runner()->describe()[0];
        $context = ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true]];

        $named = ($descriptor->dynamicNote)(self::USER_ID, $context + ['message_text' => 'Search my files in Company CRM']);
        $other = ($descriptor->dynamicNote)(self::USER_ID, $context + ['message_text' => 'Search my files']);

        self::assertIsString($named);
        self::assertIsString($other);
        foreach ($reads as $tool) {
            $line = self::toolLine($other, $tool['name']);
            self::assertStringContainsString(McpToolPrompt::oneLine($tool['description'], PHP_INT_MAX), $line, $tool['name'].': the whole description');
            // The arguments are read from the signature only: the description names some of them too.
            $signature = explode(' — ', $line, 2)[0];
            foreach (array_keys($tool['inputSchema']['properties']) as $argument) {
                self::assertMatchesRegularExpression('/(?:\(|, |; |optional: )'.preg_quote($argument, '/').'(?=[:,;)])/', $signature, $tool['name'].': argument '.$argument);
            }

            $line = self::toolLine($named, $tool['name']);
            self::assertStringContainsString("\n          arguments, as JSON of this schema: {", $line, $tool['name'].': the schema of a named connection');
            foreach (self::propertyNames($tool['inputSchema']) as $property) {
                self::assertStringContainsString('"'.$property.'":', $line, $tool['name'].': schema field '.$property);
            }
        }
    }

    /**
     * The planner note's entry of one tool: its line and the schema line under it.
     */
    private static function toolLine(string $note, string $tool): string
    {
        self::assertSame(1, preg_match('/^      - '.preg_quote($tool, '/').'\b.*(?:\n {10}\S.*)*/m', $note, $match), $tool.' is offered');

        return $match[0];
    }

    /**
     * Every property name of a JSON schema, nested ones included.
     *
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private static function propertyNames(array $schema): array
    {
        $names = [];
        foreach ($schema as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if ('properties' === $key) {
                foreach ($value as $name => $property) {
                    $names[] = (string) $name;
                    $names = [...$names, ...(is_array($property) ? self::propertyNames($property) : [])];
                }
                continue;
            }
            $names = [...$names, ...self::propertyNames($value)];
        }

        return $names;
    }
}
