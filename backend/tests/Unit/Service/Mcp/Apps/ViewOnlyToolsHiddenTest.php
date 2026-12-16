<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp\Apps;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\Entity\McpServerConfig;
use App\Repository\ConfigRepository;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Permissions\McpToolPermissions;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use App\Service\Tool\Source\McpClientToolSource;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A tool only its view calls (Grafana's `grafana_app_viz_renderer`,
 * `visibility: ["app"]`) is in no list a model reads: the planner and the
 * chat loop (the registry's catalog and {@see McpClientToolSource}, which
 * also feeds the hub), and the Messages and OpenAI gateways
 * ({@see McpToolCatalogAdapter}). The tool permissions page still has it.
 */
final class ViewOnlyToolsHiddenTest extends TestCase
{
    private const RENDERER = 'grafana_app_viz_renderer';
    private const FIXTURE = __DIR__.'/../../../../Fixtures/mcp-apps/grafana-tools-list-views.json';

    private McpServerConfig $server;
    private McpToolRegistry $registry;

    protected function setUp(): void
    {
        $this->server = new McpServerConfig();
        $this->server->setUserId(7)->setName('Grafana')->setUrl('https://8.8.8.8/mcp')->setEnabled(true);
        (new \ReflectionProperty($this->server, 'id'))->setValue($this->server, 42);

        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findEnabledByUser')->willReturn([$this->server]);
        $this->registry = new McpToolRegistry($this->client(), $servers, new ArrayAdapter(), new NullLogger());
    }

    public function testTheRegistryListsItOnlyForThePermissionsPage(): void
    {
        self::assertContains(self::RENDERER, array_column($this->registry->allToolsFor($this->server, views: true), 'name'));

        self::assertNotContains(self::RENDERER, array_column($this->registry->toolsFor($this->server, views: true), 'name'));
        self::assertNotContains(self::RENDERER, array_column($this->registry->refresh($this->server, views: true), 'name'));
        self::assertNotContains(self::RENDERER, array_column($this->registry->cachedToolsFor($this->server, views: true) ?? [], 'name'));
        self::assertContains('render_grafana_app', array_column($this->registry->toolsFor($this->server, views: true), 'name'));
    }

    public function testThePlannerCatalogDropsIt(): void
    {
        $this->registry->refresh($this->server);

        foreach ($this->registry->catalogForUser(7) as $entry) {
            self::assertNotContains(self::RENDERER, array_column($entry['tools'], 'name'));
            self::assertContains('query_prometheus', array_column($entry['tools'], 'name'));
        }
    }

    public function testTheChatLoopAndTheHubDoNotGetIt(): void
    {
        $clientOn = $this->createStub(ConfigRepository::class);
        $clientOn->method('getValue')->willReturn('1');
        $source = new McpClientToolSource($this->registry, new McpToolCatalogAdapter($this->registry), new McpToolPermissions(), new McpClientConfig($clientOn), new MultitaskRoutingConfig($clientOn));
        $descriptors = $source->describe(7);
        $byTitle = [];
        foreach ($descriptors as $descriptor) {
            $byTitle[$descriptor->title] = $descriptor;
        }

        self::assertArrayNotHasKey(self::RENDERER, $byTitle);
        self::assertSame('ui://grafana/app.html', $byTitle['render_grafana_app']->ui?->resourceUri);
        self::assertNull($byTitle['query_prometheus']->ui);
    }

    public function testTheGatewaysDoNotGetIt(): void
    {
        $catalog = (new McpToolCatalogAdapter($this->registry))->toAnthropicTools(7, includeMutating: true);

        $names = array_column($catalog['tools'], 'name');
        self::assertNotContains('mcp__42__'.self::RENDERER, $names);
        self::assertContains('mcp__42__render_grafana_app', $names);
    }

    /**
     * Answers like mcp-grafana told that its views are shown, whatever it
     * is told: a server that does not know the capabilities keeps the tool.
     */
    private function client(): McpClient
    {
        $configRepo = $this->createStub(ConfigRepository::class);
        $configRepo->method('getValue')->willReturn(null);
        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            $body = json_decode((string) ($options['body'] ?? ''), true);
            if ('tools/list' === (is_array($body) ? ($body['method'] ?? '') : '')) {
                return new MockResponse((string) file_get_contents(self::FIXTURE), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
            }

            return new MockResponse('{"jsonrpc":"2.0","id":1,"result":{}}', ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
        });

        return new McpClient($http, new SsrfGuard(), new EncryptionService('test-secret', new NullLogger()), new McpClientConfig($configRepo), new NullLogger());
    }
}
