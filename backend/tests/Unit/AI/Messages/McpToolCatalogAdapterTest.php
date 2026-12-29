<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\Entity\McpServerConfig;
use App\Repository\ConfigRepository;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Permissions\McpToolPermissions;
use App\Service\Multitask\MultitaskRoutingConfig;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class McpToolCatalogAdapterTest extends TestCase
{
    public function testNamespacesAndSanitisesToolNames(): void
    {
        $adapter = new McpToolCatalogAdapter($this->createMock(McpToolRegistry::class));

        $this->assertSame(
            ['rag_search' => 'mcp__3__rag_search', 'weird.tool/name' => 'mcp__3__weird_tool_name'],
            $adapter->callNames(3, ['rag_search', 'weird.tool/name']),
        );
        $this->assertTrue($adapter->isOurs('mcp__1__x'));
        $this->assertFalse($adapter->isOurs('Bash'));
        $this->assertSame(
            ['serverId' => 7, 'tool' => 'memory_search'],
            $adapter->parseNamespaced('mcp__7__memory_search'),
        );
    }

    public function testToolsThatWouldShareACallNameGetOneEach(): void
    {
        $adapter = new McpToolCatalogAdapter($this->createStub(McpToolRegistry::class));
        $long = str_repeat('x', 130);
        $tools = ['notes.list', 'notes_list', 'notes/list', $long.'1', $long.'2'];

        $names = $adapter->callNames(3, $tools);

        self::assertSame('mcp__3__notes_list', $names['notes_list'], 'the tool really called that keeps the name');
        self::assertCount(5, array_unique($names));
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/', $name, 'a longer name is cut in the chat, and the mark with it');
        }
        $reversed = $adapter->callNames(3, array_reverse($tools));
        ksort($names);
        ksort($reversed);
        self::assertSame($names, $reversed, 'the order in which the server lists its tools does not matter');
    }

    public function testACallByEitherOfTwoLikeNamesReachesItsOwnTool(): void
    {
        $registry = $this->createStub(McpToolRegistry::class);
        $tool = static fn (string $name): array => ['name' => $name, 'description' => $name, 'inputSchema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => true]];
        $registry->method('catalogForUser')->willReturn([['server' => $this->server(3, 'Notes'), 'tools' => [$tool('notes.list'), $tool('notes_list')]]]);
        $adapter = new McpToolCatalogAdapter($registry);

        $snapshot = $adapter->toAnthropicTools(9);

        self::assertCount(2, $snapshot['tools']);
        foreach ($adapter->callNames(3, ['notes.list', 'notes_list']) as $tool => $callName) {
            self::assertSame($tool, $snapshot['dispatch'][$callName]['tool']);
        }
    }

    /**
     * The OpenAI-compatible API and the Messages API list a connection's
     * tools as the tool registry offers them: a tool that changes nothing
     * while reading is on, any other while acting is on.
     *
     * @param list<string> $expected
     */
    #[TestWith([true, false, ['mcp__1__find', 'mcp__1__lookup']])]
    #[TestWith([false, true, ['mcp__1__add']])]
    #[TestWith([false, false, []])]
    public function testTheReadAndActSwitchesDecideWhichToolsAreListed(bool $reads, bool $acts, array $expected): void
    {
        $registry = $this->createStub(McpToolRegistry::class);
        $registry->method('catalogForUser')->willReturn([[
            'server' => $this->server(1, 'Notes'),
            'tools' => [
                ['name' => 'find', 'description' => 'f', 'inputSchema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => true]],
                ['name' => 'lookup', 'description' => 'l', 'inputSchema' => ['type' => 'object'], 'annotations' => []],
                ['name' => 'add', 'description' => 'a', 'inputSchema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false]],
            ],
        ]]);
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => match ($key) {
            MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED => $reads ? '1' : '0',
            MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED => $acts ? '1' : '0',
            default => null,
        });

        $snapshot = (new McpToolCatalogAdapter($registry, new McpToolPermissions(), new MultitaskRoutingConfig($config)))->toAnthropicTools(9, includeMutating: true);

        $this->assertSame($expected, array_column($snapshot['tools'], 'name'));
    }

    public function testToAnthropicToolsSortsAndSkipsMutating(): void
    {
        $serverA = $this->server(2, 'Alpha');
        $serverB = $this->server(1, 'Beta');

        $registry = $this->createMock(McpToolRegistry::class);
        $registry->method('catalogForUser')->with(9)->willReturn([
            [
                'server' => $serverA,
                'tools' => [
                    [
                        'name' => 'zeta',
                        'description' => 'Z',
                        'inputSchema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]],
                        'annotations' => [],
                    ],
                    [
                        'name' => 'delete',
                        'description' => 'bad',
                        'inputSchema' => [],
                        'annotations' => ['destructiveHint' => true],
                    ],
                ],
            ],
            [
                'server' => $serverB,
                'tools' => [
                    [
                        'name' => 'alpha',
                        'description' => 'A',
                        'inputSchema' => ['type' => 'object'],
                        'annotations' => ['readOnlyHint' => true],
                    ],
                ],
            ],
        ]);

        $adapter = new McpToolCatalogAdapter($registry);
        $snapshot = $adapter->toAnthropicTools(9);

        $names = array_column($snapshot['tools'], 'name');
        $this->assertSame(['mcp__1__alpha', 'mcp__2__zeta'], $names);
        $this->assertArrayHasKey('mcp__1__alpha', $snapshot['dispatch']);
        $this->assertArrayNotHasKey('mcp__2__delete', $snapshot['dispatch']);
        $this->assertSame('object', $snapshot['tools'][0]['input_schema']['type']);
    }

    private function server(int $id, string $name): McpServerConfig
    {
        $server = new McpServerConfig();
        $server->setUserId(9);
        $server->setName($name);
        $server->setUrl('https://example.test/mcp');
        $server->setEnabled(true);

        $ref = new \ReflectionProperty(McpServerConfig::class, 'id');
        $ref->setValue($server, $id);

        return $server;
    }
}
