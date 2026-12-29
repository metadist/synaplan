<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp\Permissions;

use App\Entity\McpServerConfig;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\Permissions\McpApprovalConnection;
use App\Service\Mcp\Permissions\McpToolPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpApprovalConnectionTest extends TestCase
{
    public function testNamesTheViewersOwnConnectionAndLinksItsPermissions(): void
    {
        $server = (new McpServerConfig())->setUserId(7)->setName('Notion')->setUrl('https://mcp.notion.com/mcp');
        $servers = $this->createMock(McpServerConfigRepository::class);
        $servers->expects(self::once())->method('findByIdAndUser')->with(12, 7)->willReturn($server);

        $row = (new McpApprovalConnection($servers, new McpToolPermissions()))->decorate(['tool' => 'mcp:12:search'], 7);

        self::assertSame(['id' => 12, 'name' => 'Notion', 'permissions_path' => '/apps/notion?tab=permissions'], $row['connection']);
    }

    public function testAnotherPersonsConnectionIsNeverRevealed(): void
    {
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturn(null);

        $row = (new McpApprovalConnection($servers, new McpToolPermissions()))->decorate(['tool' => 'mcp:12:search', 'canAlwaysAllow' => true], 8);

        self::assertArrayNotHasKey('connection', $row);
        self::assertFalse($row['canAlwaysAllow'], 'the tool is set to Auto on the viewer\'s own connection only');
    }

    /**
     * "Always allow" sets the tool to Auto. The approval of a tool that is on
     * Auto already came from elsewhere, such as a saved task that asks before
     * it writes, and the click would change nothing.
     */
    #[DataProvider('connectionChoices')]
    public function testAlwaysAllowIsOfferedOnlyWhileTheConnectionAsks(string $policy, bool $offered): void
    {
        $server = (new McpServerConfig())->setUserId(7)->setName('Notion')->setUrl('https://mcp.example.com/mcp')->setToolPolicy($policy);
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturn($server);
        $decorator = new McpApprovalConnection($servers, new McpToolPermissions());

        self::assertSame($offered, $decorator->decorate(['tool' => 'mcp:12:notes:add', 'canAlwaysAllow' => true], 7)['canAlwaysAllow']);
        self::assertFalse($decorator->decorate(['tool' => 'mcp:12:notes:add', 'canAlwaysAllow' => false], 7)['canAlwaysAllow'], 'decided already, or not a write');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function connectionChoices(): iterable
    {
        yield 'set to ask' => ['{"tools":{"notes:add":"approve"}}', true];
        yield 'set to Auto' => ['{"tools":{"notes:add":"auto"}}', false];
        yield 'never touched, so Auto' => ['', false];
        yield 'blocked since the card was opened' => ['{"tools":{"notes:add":"block"}}', false];
        yield 'another tool asks' => ['{"tools":{"notes":"approve"}}', false];
    }

    public function testANonMcpToolIsLeftAlone(): void
    {
        $servers = $this->createMock(McpServerConfigRepository::class);
        $servers->expects(self::never())->method('findByIdAndUser');
        $decorator = new McpApprovalConnection($servers, new McpToolPermissions());

        self::assertSame(['tool' => 'agent.publish'], $decorator->decorate(['tool' => 'agent.publish'], 7));
        self::assertSame(['tool' => 'mcp:x:y'], $decorator->decorate(['tool' => 'mcp:x:y'], 7));
        self::assertSame([], $decorator->decorate([], 7));
    }
}
