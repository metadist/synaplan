<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp\Apps;

use App\Entity\McpServerConfig;
use App\Repository\ConfigRepository;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * opencloud-mcp words its tools for a host that shows views ("the user sees
 * the result in a view already"). Once views are off for a connection, the
 * registry asks the server again instead of serving that list.
 */
final class McpToolRegistryCacheTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../../../Fixtures/mcp-apps/';

    /** @var list<bool> whether each tools/list advertised views */
    private array $lists = [];

    public function testSwitchingViewsOffReadsTheToolsAgain(): void
    {
        $registry = $this->registry();
        $server = $this->server();

        $withViews = $registry->toolsFor($server, views: true);
        $withoutViews = $registry->toolsFor($server);
        $again = $registry->toolsFor($server);

        self::assertSame([true, false], $this->lists);
        self::assertStringContainsString('in a view', self::description($withViews, 'list_folder'));
        self::assertStringNotContainsString('in a view', self::description($withoutViews, 'list_folder'));
        self::assertSame($withoutViews, $again);
        self::assertSame($withoutViews, $registry->cachedToolsFor($server));
        self::assertSame($withViews, $registry->cachedToolsFor($server, views: true));
    }

    private function registry(): McpToolRegistry
    {
        $configRepo = $this->createStub(ConfigRepository::class);
        $configRepo->method('getValue')->willReturn(null);
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $body = json_decode((string) ($options['body'] ?? ''), true);
            if (!is_array($body) || 'tools/list' !== ($body['method'] ?? '')) {
                return new MockResponse('{"jsonrpc":"2.0","id":1,"result":{}}', ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
            }
            $views = [] !== ($body['params']['_meta'][McpClient::CLIENT_CAPABILITIES_META] ?? []);
            $this->lists[] = $views;
            $fixture = $views ? 'opencloud-mcp-tools-list-views.json' : 'opencloud-mcp-tools-list-text.json';

            return new MockResponse((string) file_get_contents(self::FIXTURES.$fixture), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
        });
        $client = new McpClient($http, new SsrfGuard(), new EncryptionService('test-secret', new NullLogger()), new McpClientConfig($configRepo), new NullLogger());

        return new McpToolRegistry($client, $this->createStub(McpServerConfigRepository::class), new ArrayAdapter(), new NullLogger());
    }

    private function server(): McpServerConfig
    {
        $server = new McpServerConfig();
        $server->setUserId(7)->setName('OpenCloud')->setUrl('https://8.8.8.8/mcp');
        (new \ReflectionProperty($server, 'id'))->setValue($server, 42);

        return $server;
    }

    /**
     * @param list<array{name: string, description: string}> $tools
     */
    private static function description(array $tools, string $name): string
    {
        foreach ($tools as $tool) {
            if ($name === $tool['name']) {
                return $tool['description'];
            }
        }

        return '';
    }
}
