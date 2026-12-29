<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Source;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\Entity\McpServerConfig;
use App\Repository\ConfigRepository;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Permissions\McpToolPermissions;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Tool\Policy\McpToolMeta;
use App\Service\Tool\SideEffect;
use App\Service\Tool\Source\McpClientToolSource;
use App\Service\Tool\ToolRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class McpClientToolSourceTest extends TestCase
{
    public function testASharedConnectionPublishesReadsAndHidesWrites(): void
    {
        $tools = $this->describe(shared: [$this->tool('search', true), $this->tool('update', false)]);

        self::assertCount(1, $tools);
        self::assertSame('mcp:9:search', $tools[0]->name);
        self::assertSame(SideEffect::Read, $tools[0]->sideEffect);
        self::assertSame('auto', $tools[0]->meta[McpToolMeta::CONNECTION_OUTCOME]);
        self::assertTrue($tools[0]->meta['shared']);
    }

    public function testASharedMemberNeverSeesAToolTheOwnerBlocked(): void
    {
        $tools = $this->describe(shared: [$this->tool('search', true), $this->tool('fetch', true)], policy: '{"v":1,"tools":{"search":"block"}}');

        self::assertSame(['mcp:9:fetch'], array_map(static fn ($tool): string => $tool->name, $tools));
    }

    public function testAnOwnConnectionCarriesItsChoiceAndKeepsBlockedToolsForTheRefusal(): void
    {
        $tools = $this->describe(
            own: [$this->tool('search', true), $this->tool('update', false), $this->tool('remove', false, true)],
            policy: '{"v":1,"tools":{"update":"approve","remove":"block"}}',
        );

        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool->name] = $tool;
        }
        self::assertSame('auto', $byName['mcp:9:search']->meta[McpToolMeta::CONNECTION_OUTCOME]);
        self::assertSame('approve', $byName['mcp:9:update']->meta[McpToolMeta::CONNECTION_OUTCOME]);
        self::assertSame('block', $byName['mcp:9:remove']->meta[McpToolMeta::CONNECTION_OUTCOME]);
        self::assertSame('https://crm.example.com/mcp', $byName['mcp:9:update']->meta[McpToolMeta::SERVER_URL]);
    }

    public function testDestructiveToolsDefaultToApproveAndWritesToAuto(): void
    {
        $tools = $this->describe(own: [$this->tool('update', false, false), $this->tool('remove', false, true)]);

        self::assertSame('auto', $tools[0]->meta[McpToolMeta::CONNECTION_OUTCOME]);
        self::assertSame('approve', $tools[1]->meta[McpToolMeta::CONNECTION_OUTCOME]);
    }

    public function testAToolWithoutHintsIsDestructiveAndAsks(): void
    {
        $bare = ['name' => 'mystery', 'description' => 'mystery', 'inputSchema' => ['type' => 'object'], 'annotations' => []];
        $tools = $this->describe(own: [$bare, $this->tool('change', false)]);

        foreach ($tools as $tool) {
            self::assertSame(SideEffect::Destructive, $tool->sideEffect);
            self::assertSame('approve', $tool->meta[McpToolMeta::CONNECTION_OUTCOME]);
        }
    }

    /** A shared connection hands out reads; a tool nobody declared a read is not one. */
    public function testASharedConnectionPublishesOnlyToolsDeclaredReadOnly(): void
    {
        $bare = ['name' => 'mystery', 'description' => 'mystery', 'inputSchema' => ['type' => 'object'], 'annotations' => []];
        $tools = $this->describe(shared: [$this->tool('search', true), $bare, $this->tool('odd', true, true)]);

        self::assertSame(['mcp:9:search'], array_map(static fn ($tool): string => $tool->name, $tools));
    }

    /** Two tools with one call name would leave the person without any tool. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testToolsWhoseNamesDifferOnlyInTheirSignsAreAllOffered(bool $shared): void
    {
        $tools = [$this->tool('notes.list', true), $this->tool('notes_list', true)];
        $source = $this->source(own: $shared ? [] : $tools, shared: $shared ? $tools : []);

        $registry = new ToolRegistry([$source]);

        self::assertSame(['mcp:9:notes.list', 'mcp:9:notes_list'], array_map(static fn ($tool): string => $tool->name, $registry->forUser(7)));
        self::assertSame('mcp:9:notes_list', $registry->get(7, 'mcp__9__notes_list')?->name);
        self::assertSame('mcp:9:notes.list', $registry->get(7, $registry->forUser(7)[0]->callName())?->name);
    }

    public function testWithConnectionIdsOnlyThoseAreAskedAndNoSharedOne(): void
    {
        $server = (new McpServerConfig())->setName('Company')->setUrl('https://crm.example.com/mcp');
        (new \ReflectionProperty($server, 'id'))->setValue($server, 9);
        $registry = $this->createMock(McpToolRegistry::class);
        $registry->expects(self::once())->method('catalogForUser')->with(7, [9])->willReturn([['server' => $server, 'tools' => [$this->tool('search', true)]]]);
        $registry->expects(self::never())->method('sharedCatalogFor');

        $tools = (new McpClientToolSource($registry, new McpToolCatalogAdapter($registry), new McpToolPermissions(), self::client(true), self::routing()))->describe(7, [McpClientToolSource::CONTEXT_SERVER_IDS => [9, 'x']]);

        self::assertSame(['mcp:9:search'], array_map(static fn ($tool): string => $tool->name, $tools));
    }

    public function testWhileTheMcpClientIsOffNoConnectionIsATool(): void
    {
        $registry = $this->createMock(McpToolRegistry::class);
        $registry->expects(self::never())->method('catalogForUser');
        $registry->expects(self::never())->method('sharedCatalogFor');

        $tools = (new McpClientToolSource($registry, $this->createStub(McpToolCatalogAdapter::class), new McpToolPermissions(), self::client(false), self::routing()))->describe(7);

        self::assertSame([], $tools);
    }

    /**
     * "Read from connected tools" and "Act through connected tools": a tool
     * that changes nothing needs the first, any other the second.
     *
     * @param list<string> $expected
     */
    #[TestWith([true, false, ['mcp:9:search', 'mcp:9:lookup', 'mcp:9:search-shared']])]
    #[TestWith([false, true, ['mcp:9:update', 'mcp:9:remove']])]
    #[TestWith([false, false, []])]
    public function testTheReadAndActSwitchesDecideWhichToolsThereAre(bool $reads, bool $acts, array $expected): void
    {
        // A tool without hints counts as a read here, as for the planner's mcp_fetch step.
        $bare = ['name' => 'lookup', 'description' => 'lookup', 'inputSchema' => ['type' => 'object'], 'annotations' => []];
        $tools = $this->describe(
            own: [$this->tool('search', true), $this->tool('update', false), $this->tool('remove', false, true), $bare],
            shared: [$this->tool('search-shared', true)],
            routing: self::routing($reads, $acts),
        );

        self::assertSame($expected, array_map(static fn ($tool): string => $tool->name, $tools));
    }

    /** The MCP client switch as the person's config reads it. */
    private static function client(bool $on): McpClientConfig
    {
        $config = self::createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => McpClientConfig::KEY_CLIENT_ENABLED === $key ? ($on ? '1' : '0') : null);

        return new McpClientConfig($config);
    }

    /** MULTITASK.MCP_FETCH_ENABLED and MCP_ACTION_ENABLED as the person's config reads them. */
    private static function routing(bool $reads = true, bool $acts = true): MultitaskRoutingConfig
    {
        $config = self::createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => match ($key) {
            MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED => $reads ? '1' : '0',
            MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED => $acts ? '1' : '0',
            default => null,
        });

        return new MultitaskRoutingConfig($config);
    }

    /**
     * @param list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}> $own
     * @param list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}> $shared
     *
     * @return list<\App\Service\Tool\ToolDescriptor>
     */
    private function describe(array $own = [], array $shared = [], string $policy = '{}', ?MultitaskRoutingConfig $routing = null): array
    {
        return $this->source($own, $shared, $policy, $routing)->describe(7);
    }

    /**
     * @param list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}> $own
     * @param list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}> $shared
     */
    private function source(array $own = [], array $shared = [], string $policy = '{}', ?MultitaskRoutingConfig $routing = null): McpClientToolSource
    {
        $server = (new McpServerConfig())->setName('Company')->setUrl('https://crm.example.com/mcp')->setToolPolicy($policy);
        (new \ReflectionProperty($server, 'id'))->setValue($server, 9);
        $registry = $this->createStub(McpToolRegistry::class);
        $registry->method('catalogForUser')->willReturn([] === $own ? [] : [['server' => $server, 'tools' => $own]]);
        $registry->method('sharedCatalogFor')->willReturn([] === $shared ? [] : [['server' => $server, 'tools' => $shared]]);

        return new McpClientToolSource($registry, new McpToolCatalogAdapter($registry), new McpToolPermissions(), self::client(true), $routing ?? self::routing());
    }

    /**
     * @return array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}
     */
    private function tool(string $name, bool $readOnly, ?bool $destructive = null): array
    {
        $annotations = ['readOnlyHint' => $readOnly];
        if (null !== $destructive) {
            $annotations['destructiveHint'] = $destructive;
        }

        return [
            'name' => $name,
            'description' => $name,
            'inputSchema' => ['type' => 'object'],
            'annotations' => $annotations,
        ];
    }
}
