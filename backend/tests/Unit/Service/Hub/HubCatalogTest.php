<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Hub;

use App\Entity\User;
use App\Service\Hub\HubAccess;
use App\Service\Hub\HubCatalog;
use App\Service\Hub\HubSharing;
use App\Service\Hub\HubTool;
use App\Service\Tool\Exception\DuplicateToolNameException;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\DefinitionAssistantPolicyProvider;
use App\Service\Tool\Policy\McpToolMeta;
use App\Service\Tool\Policy\NullGroupPolicyProvider;
use App\Service\Tool\SideEffect;
use App\Service\Tool\Source\McpClientToolSource;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Service\Tool\ToolSourceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class HubCatalogTest extends TestCase
{
    use ConfigRowsTrait;

    private const USER_ID = 7;

    /** @var list<array<string, mixed>> */
    private array $contexts = [];

    private ?int $collidesIn = null;

    protected function setUp(): void
    {
        $this->configRows = ['0|TOOLS|APPROVALS_ENABLED' => '1'];
        $this->shareRows(self::USER_ID, ['mcp:95' => 'all', 'mcp:50' => 'all', 'custom:3' => 'read', 'custom:4' => 'all', 'custom:9' => 'all']);
    }

    public function testAClientThatMayWriteSeesEverySharedToolItIsAllowed(): void
    {
        $tools = $this->catalog()->toolsFor($this->user(), $this->access(write: true));

        self::assertSame(
            ['mcp__95__search' => 'auto', 'mcp__95__create_issue' => 'auto', 'mcp__95__delete_issue' => 'approve', 'custom__3__weather' => 'auto', 'custom__4__post_note' => 'approve'],
            self::permissions($tools),
            'a blocked tool, the shared Notion and someone else\'s custom tool stay out',
        );
        $search = $tools[0];
        self::assertSame('Jira · search', $search->title);
        self::assertSame(['kind' => 'mcp', 'id' => 95, 'name' => 'Jira'], $search->toArray()['service']);
        self::assertSame(['readOnlyHint' => true], $search->annotations, 'the service\'s hints as they came');
        self::assertSame(['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true], $tools[4]->annotations, 'a custom tool gets hints from its declared class');
        self::assertStringContainsString('"annotations":{}', (string) json_encode($tools[2]->toArray()), 'a tool without hints sends an object, as the schema says');
        self::assertStringContainsString('"inputSchema":{"type":"object","properties":{}}', (string) json_encode($tools[3]->toArray()), 'a decoded {} goes out as an object');
    }

    public function testReadSharingAndAReadGrantReachOnlyReadOnlyTools(): void
    {
        self::assertSame(['mcp__95__search', 'custom__3__weather'], array_keys(self::permissions($this->catalog()->toolsFor($this->user(), $this->access(write: false)))));

        $this->shareRows(self::USER_ID, ['mcp:95' => 'read', 'custom:4' => 'read']);
        self::assertSame(['mcp__95__search'], array_keys(self::permissions($this->catalog()->toolsFor($this->user(), $this->access(write: true)))), 'read sharing keeps writes out for every client');
    }

    public function testWithoutApprovalsNothingThatWouldAskIsOffered(): void
    {
        unset($this->configRows['0|TOOLS|APPROVALS_ENABLED']);

        self::assertSame(['mcp__95__search', 'mcp__95__create_issue', 'custom__3__weather'], array_keys(self::permissions($this->catalog()->toolsFor($this->user(), $this->access(write: true)))));
    }

    public function testNothingForAClientWithoutAHubGrant(): void
    {
        self::assertSame([], $this->catalog()->toolsFor($this->user(), new HubAccess(false, false, HubAccess::VIA_API, 'api_key:1')));
    }

    public function testNothingWhileTheHubIsSwitchedOff(): void
    {
        $this->configRows['0|TOOLS|HUB_ENABLED'] = '0';

        self::assertSame([], $this->catalog()->toolsFor($this->user(), $this->access(write: true)));
    }

    public function testNothingUntilThePersonSharesAService(): void
    {
        $this->shareRows(self::USER_ID, []);

        self::assertSame([], $this->catalog()->toolsFor($this->user(), $this->access(write: true)));
        self::assertSame([], $this->contexts, 'no service is asked for its tools');
    }

    public function testOnlyTheSharedConnectionsAreAskedForTheirTools(): void
    {
        $this->catalog()->toolsFor($this->user(), $this->access(write: true));
        $this->shareRows(self::USER_ID, ['custom:3' => 'read']);
        $this->catalog()->toolsFor($this->user(), $this->access(write: true));

        self::assertSame([
            [McpClientToolSource::CONTEXT_SERVER_IDS => [95]],
            [McpClientToolSource::CONTEXT_SERVER_IDS => [50]],
            [McpClientToolSource::CONTEXT_SERVER_IDS => []],
        ], $this->contexts, 'each shared connection on its own; with only a custom tool shared, none');
    }

    public function testAConnectionWhoseToolsCollideLeavesOutOnlyItself(): void
    {
        $this->collidesIn = 95;

        self::assertSame(['custom__3__weather', 'custom__4__post_note'], array_keys(self::permissions($this->catalog()->toolsFor($this->user(), $this->access(write: true)))));
    }

    public function testATooLongCustomNameIsCutAndFindNamesOnlyCatalogTools(): void
    {
        $catalog = $this->catalog();

        self::assertSame('mcp__95__search', $catalog->find($this->user(), $this->access(write: true), 'mcp__95__search')?->name);
        self::assertNull($catalog->find($this->user(), $this->access(write: true), 'mcp:95:blocked_tool'), 'the registry name is no way in');
        self::assertNull($catalog->find($this->user(), $this->access(write: true), 'mcp__95__blocked_tool'));
        self::assertNull($catalog->find($this->user(), $this->access(write: false), 'mcp__95__create_issue'));
    }

    /**
     * @param list<HubTool> $tools
     *
     * @return array<string, string>
     */
    private static function permissions(array $tools): array
    {
        $out = [];
        foreach ($tools as $tool) {
            $out[$tool->name] = $tool->permission;
        }

        return $out;
    }

    private function catalog(): HubCatalog
    {
        $config = $this->configOverRows();
        $tools = new ToolsConfig($config);
        $seen = function (array $context): void {
            $this->contexts[] = $context;
            if (null !== $this->collidesIn && [$this->collidesIn] === ($context[McpClientToolSource::CONTEXT_SERVER_IDS] ?? null)) {
                throw new DuplicateToolNameException(sprintf('mcp__%d__search', $this->collidesIn));
            }
        };

        return new HubCatalog(
            new ToolRegistry([self::source(ToolSource::Mcp, self::mcpTools(), $seen), self::source(ToolSource::Custom, self::customTools())]),
            new HubSharing($config),
            $tools,
            new ApprovalPolicy($tools, new NullGroupPolicyProvider(), new DefinitionAssistantPolicyProvider()),
            new NullLogger(),
        );
    }

    /**
     * @param list<ToolDescriptor> $descriptors
     */
    private static function source(ToolSource $kind, array $descriptors, ?\Closure $seen = null): ToolSourceInterface
    {
        return new readonly class($kind, $descriptors, $seen) implements ToolSourceInterface {
            /**
             * @param list<ToolDescriptor> $descriptors
             */
            public function __construct(private ToolSource $kind, private array $descriptors, private ?\Closure $seen)
            {
            }

            public function source(): ToolSource
            {
                return $this->kind;
            }

            public function describe(int $userId, array $context = []): array
            {
                if (null !== $this->seen) {
                    ($this->seen)($context);
                }
                $ids = $context[McpClientToolSource::CONTEXT_SERVER_IDS] ?? null;
                if (ToolSource::Mcp !== $this->kind || !is_array($ids)) {
                    return $this->descriptors;
                }

                return array_values(array_filter($this->descriptors, static fn (ToolDescriptor $tool): bool => in_array($tool->meta['serverId'] ?? null, $ids, true)));
            }
        };
    }

    /**
     * @return list<ToolDescriptor>
     */
    private static function mcpTools(): array
    {
        $tool = static fn (int $serverId, string $server, string $name, SideEffect $class, string $outcome, array $hints, bool $shared = false): ToolDescriptor => new ToolDescriptor(
            sprintf('mcp:%d:%s', $serverId, $name),
            $name,
            'Does '.$name,
            ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]],
            $class,
            ToolSource::Mcp,
            self::USER_ID,
            meta: ['serverId' => $serverId, 'serverName' => $server, 'tool' => $name, McpToolMeta::CONNECTION_OUTCOME => $outcome, 'gatewayName' => sprintf('mcp__%d__%s', $serverId, $name), 'annotations' => $hints] + ($shared ? ['shared' => true] : []),
        );

        return [
            $tool(95, 'Jira', 'search', SideEffect::Read, 'auto', ['readOnlyHint' => true]),
            $tool(95, 'Jira', 'create_issue', SideEffect::Write, 'auto', ['destructiveHint' => false]),
            $tool(95, 'Jira', 'delete_issue', SideEffect::Destructive, 'approve', []),
            $tool(95, 'Jira', 'blocked_tool', SideEffect::Read, 'block', ['readOnlyHint' => true]),
            $tool(50, 'Shared Notion', 'notion-search', SideEffect::Read, 'auto', ['readOnlyHint' => true], shared: true),
        ];
    }

    /**
     * @return list<ToolDescriptor>
     */
    private static function customTools(): array
    {
        $tool = static fn (int $id, string $name, SideEffect $class, int $owner): ToolDescriptor => new ToolDescriptor(
            'custom:'.$name,
            ucfirst($name),
            'Custom '.$name,
            [],
            $class,
            ToolSource::Custom,
            $owner,
            meta: ['toolId' => $id, 'shared' => self::USER_ID !== $owner],
        );

        return [
            $tool(3, 'weather', SideEffect::Read, self::USER_ID),
            $tool(4, 'post_note', SideEffect::Write, self::USER_ID),
            $tool(9, 'team_tool', SideEffect::Read, 8),
        ];
    }

    private function access(bool $write): HubAccess
    {
        return new HubAccess(true, $write, HubAccess::VIA_API, 'api_key:1');
    }

    private function user(): User
    {
        $user = new User();
        (new \ReflectionProperty($user, 'id'))->setValue($user, self::USER_ID);

        return $user;
    }
}
