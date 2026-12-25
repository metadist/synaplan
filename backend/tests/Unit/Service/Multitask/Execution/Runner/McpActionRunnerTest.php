<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\Approval;
use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\PromptMeta;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Repository\ConfigRepository;
use App\Repository\McpServerConfigRepository;
use App\Repository\PromptMetaRepository;
use App\Repository\PromptRepository;
use App\Service\Mcp\AtlassianToolArguments;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Runner\McpActionRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Prompt\PromptService;
use App\Service\Runtime\RuntimeProfile;
use App\Service\SavedTask\SavedTaskContinuationOptions;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\ToolGateDoubles;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * `mcp_action` node contract: the write gate chain on top of the read gates
 * (per-tool permissions: Block never offered, destructive tools ask), plus the dynamic
 * planner sub-catalog that only advertises declared write tools that
 * are not set to Block.
 */
final class McpActionRunnerTest extends TestCase
{
    use ToolGateDoubles;

    private const USER_ID = 7;

    /** @var list<array<string, mixed>> */
    private array $serverTools = [
        ['name' => 'search_pages', 'description' => 'Find wiki pages', 'inputSchema' => ['properties' => ['query' => ['type' => 'string']]], 'annotations' => []],
        ['name' => 'create_page', 'description' => 'Create a Confluence page', 'inputSchema' => ['properties' => ['title' => ['type' => 'string'], 'content' => ['type' => 'string']]], 'annotations' => ['readOnlyHint' => false]],
        ['name' => 'delete_page', 'description' => 'Delete a page', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true]],
    ];

    private function server(bool $enabled = true, string $toolPolicy = '{}'): McpServerConfig
    {
        $server = new McpServerConfig();
        $server->setUserId(self::USER_ID)->setName('Confluence')->setUrl('https://8.8.8.8/mcp')
            ->setEnabled($enabled)->setToolPolicy($toolPolicy);
        (new \ReflectionProperty($server, 'id'))->setValue($server, 5);

        return $server;
    }

    /**
     * @param array<string, string> $flags         BCONFIG values by "GROUP.SETTING"
     * @param array<string, string> $topicMetaRows BPROMPTMETA key => value for the resolved topic
     */
    private function runner(
        array $flags = ['MCP.CLIENT_ENABLED' => '1', 'MULTITASK.MCP_ACTION_ENABLED' => '1'],
        array $topicMetaRows = ['tool_mcp' => '1'],
        ?McpServerConfig $server = null,
        string $callToolResultText = 'Created page "Launch plan" at https://wiki.example.com/x/abc',
        bool $toolIsError = false,
        ?LoggerInterface $logger = null,
        int $httpStatus = 200,
        string $locale = 'en',
        ?ToolExecutionGate $gate = null,
    ): McpActionRunner {
        $configRepo = $this->createMock(ConfigRepository::class);
        $configRepo->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => $flags["{$group}.{$setting}"] ?? null,
        );

        $httpFactory = function (string $method, string $url, array $options) use ($callToolResultText, $toolIsError, $httpStatus): MockResponse {
            $body = json_decode((string) ($options['body'] ?? ''), true);
            $rpcMethod = is_array($body) ? ($body['method'] ?? '') : '';

            $result = match ($rpcMethod) {
                'tools/list' => ['tools' => $this->serverTools],
                'tools/call' => ['content' => [['type' => 'text', 'text' => $callToolResultText]], 'isError' => $toolIsError],
                default => [],
            };

            return new MockResponse(
                (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]),
                ['http_code' => 'tools/call' === $rpcMethod ? $httpStatus : 200, 'response_headers' => ['content-type' => 'application/json']],
            );
        };

        $clientConfig = new McpClientConfig($configRepo);
        $client = new McpClient(
            new MockHttpClient($httpFactory),
            new SsrfGuard(),
            new EncryptionService('test-secret', new NullLogger()),
            $clientConfig,
            new NullLogger(),
        );

        $servers = $this->createMock(McpServerConfigRepository::class);
        $resolved = $server ?? $this->server();
        $servers->method('findByIdAndUser')->willReturnCallback(
            static fn (int $id, int $userId): ?McpServerConfig => 5 === $id && self::USER_ID === $userId ? $resolved : null,
        );
        $servers->method('findEnabledByUser')->willReturn([$resolved]);

        return new McpActionRunner(
            $client,
            new McpToolRegistry($client, $servers, new ArrayAdapter(), new NullLogger()),
            $servers,
            $clientConfig,
            new MultitaskRoutingConfig($configRepo),
            $this->promptService($topicMetaRows),
            $logger ?? new NullLogger(),
            new AtlassianToolArguments($client, new NullLogger()),
            $gate ?? $this->openToolGate(),
            $this->accountsSpeaking($locale),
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
    private function context(array $options = [], ?RuntimeProfile $profile = null): NodeContext
    {
        $message = $this->createMock(Message::class);
        $message->method('getText')->willReturn('Create a Confluence page about the launch plan');
        $message->method('getUserId')->willReturn(self::USER_ID);
        $message->method('getFiles')->willReturn(new ArrayCollection([]));
        $message->method('getFileText')->willReturn('');

        return new NodeContext($message, [], self::USER_ID, ['topic' => 'general'] + (null !== $profile ? ['runtime_profile' => $profile] : []), $options);
    }

    private function node(string $tool = 'create_page', int $serverId = 5): TaskNode
    {
        return new TaskNode('n1', Capability::McpAction, [], ['arguments' => ['title' => 'Launch plan', 'content' => 'Summary…']], [
            'server_id' => $serverId,
            'tool' => $tool,
        ]);
    }

    public function testWriteActionSucceedsOnWriteEnabledServer(): void
    {
        $result = $this->runner()->run($this->node(), $this->context());

        self::assertTrue($result->isSuccessful(), (string) $result->error);
        self::assertStringContainsString('Created page "Launch plan"', (string) $result->text);
        self::assertSame('Confluence · create_page', $result->metadata['query']);
        self::assertTrue($result->metadata['mcp']['write']);
    }

    /** A step after a pause is decided like one before it: nobody is watching. */
    public function testAStepAfterAPauseIsDecidedAsUnattended(): void
    {
        $config = $this->createStub(ToolsConfig::class);
        $config->method('isApprovalsEnabled')->willReturn(true);
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn(new ToolDescriptor('mcp:5:create_page', 'create_page', '', [], SideEffect::Write, ToolSource::Mcp, self::USER_ID));
        $policy = $this->createStub(ApprovalPolicy::class);
        $policy->method('decide')->willReturnCallback(
            static fn (ToolDescriptor $tool, int $actorId, PolicyContext $context): PolicyOutcome => PolicyContext::Unattended === $context ? PolicyOutcome::Approve : PolicyOutcome::Auto,
        );
        $approvals = $this->createStub(ApprovalService::class);
        $approvals->method('request')->willReturnCallback(
            static fn (ToolDescriptor $tool, array $args, string $requestedBy): Approval => new Approval(self::USER_ID, $requestedBy, $tool->name, 'write', time() + 60),
        );
        $gate = new ToolExecutionGate($config, $registry, $policy, $approvals, ApprovalsTranslator::create());
        $run = new SavedTaskRun(5, 'manual');
        (new \ReflectionProperty($run, 'id'))->setValue($run, 8);

        $options = SavedTaskContinuationOptions::of($run, new SavedTask(self::USER_ID, 12, 'Weekly report'));

        self::assertTrue($this->runner(gate: $gate)->run($this->node(), $this->context($options))->isWaitingApproval());
    }

    public function testUnresolvedPlaceholderIsNeverSent(): void
    {
        $node = new TaskNode('n2', Capability::McpAction, [], ['arguments' => ['title' => '$n1.page_title', 'content' => 'x']], [
            'server_id' => 5,
            'tool' => 'create_page',
        ]);

        $result = $this->runner()->run($node, $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertTrue($result->isReportableFailure());
        self::assertStringContainsString('nothing was sent to Confluence and nothing was changed', (string) $result->error);
    }

    #[DataProvider('blockedToolRefusals')]
    public function testBlockedToolIsRefusedBeforeAnythingIsSentInTheAccountLanguage(string $locale, string $refusal): void
    {
        $result = $this->runner(server: $this->server(toolPolicy: '{"v":1,"tools":{"create_page":"block"}}'), locale: $locale)
            ->run($this->node(), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertSame($refusal, $result->error);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function blockedToolRefusals(): iterable
    {
        yield 'English' => ['en', "the tool 'create_page' is blocked in the permissions of this connection. [Change permission](/apps/mcp?server=5&tab=permissions)"];
        yield 'German' => ['de', 'Das Tool „create_page“ ist in den Berechtigungen dieser Verbindung blockiert. [Berechtigung ändern](/apps/mcp?server=5&tab=permissions)'];
    }

    public function testDestructiveToolIsNotRefusedByTheRunnerItself(): void
    {
        $result = $this->runner()->run($this->node(tool: 'delete_page'), $this->context());

        self::assertStringNotContainsString('destructive', (string) $result->error);
        self::assertStringNotContainsString('blocked', (string) $result->error);
    }

    public function testDisabledFlagsFailTheNode(): void
    {
        $result = $this->runner(flags: [])->run($this->node(), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('disabled', (string) $result->error);
    }

    public function testTopicWithoutToolMcpIsRefused(): void
    {
        $result = $this->runner(topicMetaRows: [])->run($this->node(), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('not allowed', (string) $result->error);
    }

    /** The agent's tool settings decide for a turn that carries its profile (#4135). */
    public function testAnAgentThatNamesTheServerMayWriteThereWhateverThePromptSays(): void
    {
        $profile = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [5]], null, null, []);

        $result = $this->runner(topicMetaRows: [])->run($this->node(), $this->context(profile: $profile));

        self::assertTrue($result->isSuccessful(), (string) $result->error);
    }

    public function testAnAgentThatNamesAnotherServerIsRefusedAlthoughThePromptAllowsEveryServer(): void
    {
        $profile = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [6]], null, null, []);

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
        $named = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [5]], null, null, []);
        $other = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [6]], null, null, []);

        $written = $this->runner(topicMetaRows: [])->run($this->node(), $this->context(['runtime_profile' => $named]));
        $refused = $this->runner()->run($this->node(), $this->context(['runtime_profile' => $other]));

        self::assertTrue($written->isSuccessful(), (string) $written->error);
        self::assertFalse($refused->isSuccessful());
        self::assertStringContainsString('not allowed', (string) $refused->error);
    }

    public function testTheWriteToolsOfAnAgentsServerAreOfferedToThePlanner(): void
    {
        $profile = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [5]], null, null, []);
        $descriptor = $this->runner()->describe()[0];
        self::assertNotNull($descriptor->dynamicNote);

        $note = ($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => [], 'runtime_profile' => $profile]);
        self::assertIsString($note, 'No write tool is offered although the agent has the server turned on.');
        self::assertStringContainsString('server_id 5 "Confluence"', $note);

        $other = new RuntimeProfile(null, 'general', null, [], [], ['tool_mcp' => true, 'mcp_servers' => [6]], null, null, []);
        self::assertNull(($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true], 'runtime_profile' => $other]), 'A server the agent does not name was offered.');
    }

    public function testHallucinatedToolIsRefused(): void
    {
        $result = $this->runner()->run($this->node(tool: 'made_up_tool'), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertFalse($result->isReportableFailure());
        self::assertStringContainsString('does not exist', (string) $result->error);
    }

    public function testForeignOrUnknownServerIsInvisible(): void
    {
        $result = $this->runner()->run($this->node(serverId: 999), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('not available', (string) $result->error);
    }

    public function testDynamicSubCatalogAdvertisesDeclaredWriteToolsThatAreNotBlocked(): void
    {
        $runner = $this->runner();
        $descriptor = $runner->describe()[0];
        self::assertSame(Capability::McpAction, $descriptor->capability);
        self::assertNotNull($descriptor->dynamicNote);
        self::assertTrue($descriptor->requiresDynamicNote);

        $note = ($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true]]);
        self::assertIsString($note);
        self::assertStringContainsString('server_id 5 "Confluence"', $note);
        self::assertStringContainsString('create_page(optional: title: string, content: string)', $note);
        self::assertStringNotContainsString('search_pages', $note, 'read tools belong to mcp_fetch, not mcp_action');
        self::assertStringContainsString('delete_page', $note, 'destructive tools are offered; the gate asks before they run');

        $this->serverTools[] = ['name' => 'label_page', 'description' => 'Add a label', 'inputSchema' => ['properties' => ['label' => ['type' => 'string']]], 'annotations' => ['destructiveHint' => false]];
        $additive = ($this->runner()->describe()[0]->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true]]);
        self::assertIsString($additive);
        self::assertStringContainsString('label_page', $additive, 'a tool that only adds is a write all the same');

        // Topic without tool_mcp → invisible.
        self::assertNull(($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => []]));
    }

    public function testDynamicSubCatalogHidesBlockedTools(): void
    {
        $runner = $this->runner(server: $this->server(toolPolicy: '{"v":1,"tools":{"delete_page":"block","create_page":"block"}}'));
        $descriptor = $runner->describe()[0];

        self::assertNotNull($descriptor->dynamicNote);
        self::assertNull(($descriptor->dynamicNote)(self::USER_ID, ['topic' => 'general', 'topic_metadata' => ['tool_mcp' => true]]));
    }

    public function testToolErrorIsAReportableFailureAndIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'McpActionRunner: write action reported an error',
            self::callback(static function (array $context): bool {
                return self::USER_ID === $context['user_id']
                    && 5 === $context['server_id']
                    && 'create_page' === $context['tool']
                    && ['title', 'content'] === $context['argument_keys']
                    && str_contains((string) $context['error'], 'space not found');
            }),
        );

        $result = $this->runner(
            callToolResultText: 'space not found',
            toolIsError: true,
            logger: $logger,
        )->run($this->node(), $this->context());

        self::assertTrue($result->isReportableFailure());
        self::assertStringContainsString('Confluence', (string) $result->error);
        self::assertStringContainsString('space not found', (string) $result->error);
        self::assertSame('Confluence · create_page', $result->metadata['query']);
        self::assertTrue($result->metadata['mcp']['write']);
    }

    public function testUnconfirmedWriteDoesNotClaimTheServerReportedAnError(): void
    {
        $result = $this->runner(httpStatus: 503)->run($this->node(), $this->context());

        self::assertTrue($result->isReportableFailure());
        self::assertStringContainsString("did not confirm whether 'create_page' finished", (string) $result->error);
        self::assertStringContainsString('Check Confluence before trying again', (string) $result->error);
        self::assertStringNotContainsString('reported an error', (string) $result->error);
    }
}
