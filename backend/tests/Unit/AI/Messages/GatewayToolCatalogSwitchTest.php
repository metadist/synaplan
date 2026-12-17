<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\AI\Messages\Tools\AnalyzeImageTool;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\NativeToolRegistry;
use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\Entity\McpServerConfig;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Permissions\McpToolPermissions;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\Multitask\MultitaskRoutingConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The Messages API keeps a session's connection tools for two hours. A
 * read or act switch turned off must still hold on the next request.
 */
final class GatewayToolCatalogSwitchTest extends TestCase
{
    private bool $reads = true;

    public function testTurningReadingOffDropsACachedReadToolOnTheNextRequest(): void
    {
        $catalog = $this->catalog();
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(9);

        $before = $catalog->build($user, 'session-a', []);
        $this->reads = false;
        $after = $catalog->build($user, 'session-a', []);

        self::assertArrayHasKey('mcp__1__find', $before['dispatch']);
        self::assertArrayNotHasKey('mcp__1__find', $after['dispatch']);
        self::assertSame([], array_column($after['tools'], 'name'));
    }

    private function catalog(): GatewayToolCatalog
    {
        $server = new McpServerConfig();
        $server->setUserId(9);
        $server->setName('Notes');
        $server->setUrl('https://example.test/mcp');
        $server->setEnabled(true);
        (new \ReflectionProperty(McpServerConfig::class, 'id'))->setValue($server, 1);

        $registry = $this->createStub(McpToolRegistry::class);
        $registry->method('catalogForUser')->willReturn([[
            'server' => $server,
            'tools' => [
                ['name' => 'find', 'description' => 'Find a note', 'inputSchema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => true]],
            ],
        ]]);
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(fn (int $userId, string $group, string $key): ?string => match ($key) {
            MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED => $this->reads ? '1' : '0',
            MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED => '1',
            default => null,
        });

        $gateway = $this->createStub(MessagesGatewayConfig::class);
        $gateway->method('isMcpToolsEnabled')->willReturn(true);
        $gateway->method('webSearchMode')->willReturn(MessagesGatewayConfig::WEB_SEARCH_OFF);
        $gateway->method('visionMode')->willReturn(MessagesGatewayConfig::VISION_OFF);
        $webSearch = $this->createStub(WebSearchTool::class);
        $webSearch->method('isAvailable')->willReturn(false);
        $analyzeImage = $this->createStub(AnalyzeImageTool::class);
        $analyzeImage->method('isAvailable')->willReturn(false);

        return new GatewayToolCatalog(
            new McpToolCatalogAdapter($registry, new McpToolPermissions(), new MultitaskRoutingConfig($config)),
            new NativeToolRegistry($webSearch, $this->createStub(WebFetchTool::class)),
            $analyzeImage,
            $gateway,
            new ArrayAdapter(),
            new NullLogger(),
        );
    }
}
