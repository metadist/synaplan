<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Repository\ConfigRepository;
use App\Service\Mcp\Apps\McpUiResourceParser;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\McpResponseCap;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Views of MCP servers (MCP Apps) in the client: what Synaplan tells a
 * server, what it keeps of tools and results, and how it reads a view.
 *
 * The tools/list fixtures were recorded on 2026-12-03 and trimmed to a few
 * tools: opencloud-mcp `feat/mcp-apps` (642babf) asked with and without the
 * views extension, and mcp-grafana 2.5.0 (`--enable-query`, category
 * `dsquery`) asked with it.
 */
final class McpClientViewsTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../../Fixtures/mcp-apps/';

    public function testWithoutViewsInitializeAndEveryRequestSayNoViews(): void
    {
        $captured = [];
        $this->client($this->session([self::rpc(['tools' => []])]), $captured)->listTools($this->server());

        self::assertStringContainsString('"capabilities":{}', self::raw($captured[0]));
        self::assertSame('tools/list', self::body($captured[2])['method']);
        self::assertStringContainsString('"_meta":{"'.addcslashes(McpClient::CLIENT_CAPABILITIES_META, '/').'":{}}', self::raw($captured[2]));
    }

    public function testWithViewsInitializeToolsListAndToolsCallCarryTheExtension(): void
    {
        $expected = ['extensions' => ['io.modelcontextprotocol/ui' => ['mimeTypes' => ['text/html;profile=mcp-app']]]];
        $captured = [];
        $this->client($this->session([self::rpc(['tools' => []])]), $captured)->listTools($this->server(), views: true);
        $calls = [];
        $this->client($this->session([self::rpc(['content' => []])]), $calls)->callTool($this->server(), 'list_folder', [], views: true);

        self::assertSame($expected, self::body($captured[0])['params']['capabilities']);
        self::assertSame($expected, self::body($captured[2])['params']['_meta'][McpClient::CLIENT_CAPABILITIES_META]);
        $call = self::body($calls[2]);
        self::assertSame('tools/call', $call['method']);
        self::assertSame($expected, $call['params']['_meta'][McpClient::CLIENT_CAPABILITIES_META]);
        self::assertSame('list_folder', $call['params']['name']);
    }

    public function testToolsKeepTheirViewFromTheOpenCloudRecording(): void
    {
        $tools = $this->client($this->session([self::fixture('opencloud-mcp-tools-list-views.json')]))->listTools($this->server(), views: true);
        $byName = array_column($tools, null, 'name');

        self::assertSame(['resourceUri' => 'ui://opencloud/browser', 'visibility' => ['model', 'app']], $byName['list_folder']['ui']);
        self::assertSame('ui://opencloud/shares', $byName['create_link']['ui']['resourceUri'] ?? null);
        self::assertSame('ui://opencloud/history', $byName['list_versions']['ui']['resourceUri'] ?? null);
    }

    public function testWithoutViewsOpenCloudDescribesNoView(): void
    {
        $tools = $this->client($this->session([self::fixture('opencloud-mcp-tools-list-text.json')]))->listTools($this->server());

        self::assertCount(4, $tools);
        foreach ($tools as $tool) {
            self::assertArrayNotHasKey('ui', $tool);
            self::assertStringNotContainsString('in a view', $tool['description']);
        }
    }

    public function testGrafanasRendererToolIsForItsViewOnly(): void
    {
        $tools = $this->client($this->session([self::fixture('grafana-tools-list-views.json')]))->listTools($this->server(), views: true);
        $byName = array_column($tools, null, 'name');

        self::assertSame(['app'], $byName['grafana_app_viz_renderer']['ui']['visibility'] ?? null);
        self::assertStringStartsWith('ui://grafana/viz-renderer-', (string) ($byName['grafana_app_viz_renderer']['ui']['resourceUri'] ?? ''));
        self::assertSame(['model', 'app'], $byName['render_grafana_app']['ui']['visibility'] ?? null);
        self::assertArrayNotHasKey('ui', $byName['query_prometheus']);
    }

    public function testTheDeprecatedResourceUriKeyIsRead(): void
    {
        $tools = $this->client($this->session([self::rpc(['tools' => [
            ['name' => 'old_style', '_meta' => ['ui/resourceUri' => 'ui://legacy/view']],
            ['name' => 'not_a_view', '_meta' => ['ui' => ['resourceUri' => 'https://example.org/view']]],
        ]])]))->listTools($this->server());

        self::assertSame(['resourceUri' => 'ui://legacy/view', 'visibility' => ['model', 'app']], $tools[0]['ui'] ?? null);
        self::assertArrayNotHasKey('ui', $tools[1]);
    }

    public function testCallToolKeepsTheResultMetaForTheView(): void
    {
        $meta = ['opencloud.eu/tools' => ['list_folder', 'search'], 'opencloud.eu/again' => ['name' => 'list_folder']];
        $result = $this->client($this->session([self::rpc([
            'content' => [['type' => 'text', 'text' => '3 items']],
            '_meta' => $meta,
        ])]))->callTool($this->server(), 'list_folder', ['path' => '/']);

        self::assertSame($meta, $result['meta'] ?? null);
        self::assertSame('3 items', $result['content'][0]['text']);
    }

    public function testCallToolWithoutMetaHasNoMetaKey(): void
    {
        $result = $this->client($this->session([self::rpc(['content' => [], '_meta' => []])]))->callTool($this->server(), 'search', []);

        self::assertArrayNotHasKey('meta', $result);
    }

    public function testReadResourceReturnsTheContentsOfATextView(): void
    {
        $captured = [];
        $contents = $this->client($this->session([self::rpc(['contents' => [
            ['uri' => 'ui://opencloud/browser', 'mimeType' => 'text/html;profile=mcp-app', 'text' => '<p>files</p>', '_meta' => ['ui' => ['prefersBorder' => false]]],
        ]])]), $captured)->readResource($this->server(), 'ui://opencloud/browser', views: true);

        $read = self::body($captured[2]);
        self::assertSame('resources/read', $read['method']);
        self::assertSame('ui://opencloud/browser', $read['params']['uri']);
        $view = (new McpUiResourceParser())->parse('ui://opencloud/browser', $contents, 2048 * 1024);
        self::assertSame('<p>files</p>', $view->html);
        self::assertFalse($view->prefersBorder);
    }

    public function testReadResourceReturnsABlobUnchanged(): void
    {
        $blob = base64_encode('<p>chart</p>');
        $contents = $this->client($this->session([self::rpc(['contents' => [
            ['uri' => 'ui://grafana/app.html', 'mimeType' => 'text/html; profile=mcp-app', 'blob' => $blob],
        ]])]))->readResource($this->server(), 'ui://grafana/app.html');

        self::assertSame($blob, $contents[0]['blob']);
        self::assertSame('<p>chart</p>', (new McpUiResourceParser())->parse('ui://grafana/app.html', $contents, 1024)->html);
    }

    public function testListResourcesFollowsTheCursorAndKeepsTheMeta(): void
    {
        $captured = [];
        $resources = $this->client($this->session([
            self::rpc(['resources' => [['uri' => 'ui://opencloud/browser', 'name' => 'browser', 'mimeType' => 'text/html;profile=mcp-app', '_meta' => ['ui' => ['csp' => ['connectDomains' => ['https://cloud.example.org']]]]]], 'nextCursor' => 'p2']),
            self::rpc(['resources' => [['uri' => 'ui://opencloud/shares', 'name' => 'shares'], ['uri' => 'ui://opencloud/browser']]]),
        ]), $captured)->listResources($this->server());

        self::assertSame(['ui://opencloud/browser', 'ui://opencloud/shares'], array_column($resources, 'uri'));
        self::assertSame(['https://cloud.example.org'], $resources[0]['meta']['ui']['csp']['connectDomains']);
        self::assertSame('p2', self::body($captured[3])['params']['cursor']);
        $view = (new McpUiResourceParser())->parse('ui://opencloud/browser', [['mimeType' => 'text/html;profile=mcp-app', 'text' => 'x']], 64, $resources[0]['meta']);
        self::assertSame(['https://cloud.example.org'], $view->csp['connectDomains']);
    }

    public function testAToolResultMayBeLargerThanAToolList(): void
    {
        $large = str_repeat('a', 600 * 1024);

        $result = $this->client($this->session([self::rpc(['content' => [['type' => 'text', 'text' => $large]]])]))->callTool($this->server(), 'read_file', []);
        self::assertSame($large, $result['content'][0]['text']);

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('exceeds the size limit');
        $this->client($this->session([self::rpc(['tools' => [['name' => 't', 'description' => $large]]])]))->listTools($this->server());
    }

    public function testManySmallValuesAreRefusedBeforeDecoding(): void
    {
        $blocks = rtrim(str_repeat('{"type":"text","text":""},', 100_000), ',');
        $body = '{"jsonrpc":"2.0","id":2,"result":{"content":['.$blocks.']}}';
        self::assertLessThan((new McpResponseCap())->bytesFor('tools/call'), strlen($body));

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('too many values');
        $this->client($this->session([new MockResponse($body, ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']])]))->callTool($this->server(), 'list_folder', []);
    }

    public function testALargeMediaBlockPassesTheStructureCheck(): void
    {
        $audio = base64_encode(str_repeat("\xFF", 3 * 1024 * 1024));

        $result = $this->client($this->session([self::rpc(['content' => [['type' => 'audio', 'mimeType' => 'audio/mpeg', 'data' => $audio]]])]))->callTool($this->server(), 'play', []);

        self::assertSame($audio, $result['content'][0]['data']);
    }

    public function testJsonWrappedInOneLongTextIsRefusedBeforeACallerDecodesIt(): void
    {
        // A runner decodes the text again when structuredContent is there.
        $text = '['.rtrim(str_repeat('{},', 700_000), ',').']';
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => [
            'content' => [['type' => 'text', 'text' => $text]],
            'structuredContent' => new \stdClass(),
        ]]);
        self::assertLessThan((new McpResponseCap())->bytesFor('tools/call'), strlen($body));

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('tool result exceeds the size limit');
        $this->client($this->session([new MockResponse($body, ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']])]))->callTool($this->server(), 'search', []);
    }

    public function testAHugePropertyNameCountsTowardsTheResultBudget(): void
    {
        $body = '{"jsonrpc":"2.0","id":2,"result":{"content":[],"structuredContent":{"data":{"'.str_repeat('k', 2 * 1024 * 1024).'":true}}}}';

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('tool result exceeds the size limit');
        $this->client($this->session([new MockResponse($body, ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']])]))->callTool($this->server(), 'search', []);
    }

    public function testMediaDoesNotCountTowardsTheResultBudget(): void
    {
        $blob = base64_encode(str_repeat('p', 2 * 1024 * 1024));

        $result = $this->client($this->session([self::rpc(['content' => [
            ['type' => 'text', 'text' => str_repeat('t', 512 * 1024)],
            ['type' => 'image', 'mimeType' => 'image/png', 'data' => $blob],
            ['type' => 'resource', 'resource' => ['uri' => 'file:///a.pdf', 'mimeType' => 'application/pdf', 'blob' => $blob]],
        ]])]))->callTool($this->server(), 'export', []);

        self::assertCount(3, $result['content']);
    }

    public function testALongEventStreamIsReadWithoutSplittingItIntoLines(): void
    {
        $body = str_repeat(":x\n", 2_000_000)."event: message\r\ndata: {\"jsonrpc\":\"2.0\",\"id\":2,\"result\":{\"contents\":[{\"uri\":\"ui://a/b\",\"text\":\"late\"}]}}\r\n\r\n";
        $client = $this->client($this->session([new MockResponse($body, ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream']])]));

        $before = memory_get_usage();
        memory_reset_peak_usage();
        $contents = $client->readResource($this->server(), 'ui://a/b');

        self::assertSame('late', $contents[0]['text'] ?? null);
        // Two million lines as an array would take about 100 MiB.
        self::assertLessThan(48 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testAListStopsAtTheValuesItKeepsAcrossPages(): void
    {
        $tool = static fn (string $name): array => ['name' => $name, 'inputSchema' => ['type' => 'object', 'enum' => array_fill(0, 20_000, 0)], '_meta' => ['x' => array_fill(0, 1000, 0)]];
        $captured = [];
        $tools = $this->client($this->session([
            self::rpc(['tools' => [$tool('a'), $tool('b')], 'nextCursor' => 'p2']),
            self::rpc(['tools' => [$tool('c'), $tool('d')], 'nextCursor' => 'p3']),
            self::rpc(['tools' => [$tool('e')]]),
        ]), $captured)->listTools($this->server());

        self::assertSame(['a', 'b'], array_column($tools, 'name'));
        self::assertSame(['name', 'description', 'inputSchema', 'annotations'], array_keys($tools[0]));
        $methods = array_map(static fn (array $request): string => (string) (self::body($request)['method'] ?? $request['method']), $captured);
        self::assertSame(['initialize', 'notifications/initialized', 'tools/list', 'tools/list', 'DELETE'], $methods);
    }

    public function testAResourceReadAtTheCapPassesAndOneByteMoreIsRefused(): void
    {
        $cap = new McpResponseCap(maxHtmlKb: 64, maxResourceKb: 64, maxResultKb: 64, maxMediaMb: 1);
        $limit = $cap->bytesFor('resources/read');

        $contents = $this->client($this->session([self::sizedRead($limit)]), cap: $cap)->readResource($this->server(), 'ui://a/b');
        self::assertCount(1, $contents);

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('exceeds the size limit');
        $this->client($this->session([self::sizedRead($limit + 1)]), cap: $cap)->readResource($this->server(), 'ui://a/b');
    }

    public function testADeclaredLengthOverTheCapIsRefused(): void
    {
        $body = str_repeat(' ', McpResponseCap::DEFAULT_BYTES + 1);
        $response = new MockResponse($body, ['http_code' => 200, 'response_headers' => [
            'content-type' => 'application/json',
            'content-length' => (string) strlen($body),
        ]]);

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('exceeds the size limit');
        $this->client($this->session([$response]))->listTools($this->server());
    }

    private function server(): McpServerConfig
    {
        $server = new McpServerConfig();
        $server->setUserId(7)->setName('fixture')->setUrl('https://8.8.8.8/mcp');

        return $server;
    }

    /**
     * initialize, the initialized notification, the given answers, then the
     * session DELETE.
     *
     * @param list<MockResponse> $answers
     *
     * @return list<MockResponse>
     */
    private function session(array $answers): array
    {
        return [
            self::rpc(['protocolVersion' => McpClient::PROTOCOL_VERSION], ['mcp-session-id' => 'sess-1']),
            new MockResponse('', ['http_code' => 202]),
            ...$answers,
            new MockResponse('', ['http_code' => 200]),
        ];
    }

    /**
     * @param list<MockResponse>                                                      $responses
     * @param list<array{method: string, url: string, options: array<string, mixed>}> $captured
     */
    private function client(array $responses, array &$captured = [], McpResponseCap $cap = new McpResponseCap()): McpClient
    {
        $factory = function (string $method, string $url, array $options) use (&$captured, &$responses): MockResponse {
            $captured[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? new MockResponse('', ['http_code' => 202]);
        };
        $configRepo = $this->createStub(ConfigRepository::class);
        $configRepo->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => McpClientConfig::KEY_CLIENT_ENABLED === $key ? '1' : null);

        return new McpClient(
            new MockHttpClient($factory),
            new SsrfGuard(),
            new EncryptionService('test-secret', new NullLogger()),
            new McpClientConfig($configRepo),
            new NullLogger(),
            responseCap: $cap,
        );
    }

    /**
     * @param array<string, mixed>  $result
     * @param array<string, string> $headers
     */
    private static function rpc(array $result, array $headers = []): MockResponse
    {
        return new MockResponse(
            (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => $result]),
            ['http_code' => 200, 'response_headers' => array_merge(['content-type' => 'application/json'], $headers)],
        );
    }

    private static function fixture(string $name): MockResponse
    {
        return new MockResponse((string) file_get_contents(self::FIXTURES.$name), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * A `resources/read` answer of exactly $bytes bytes.
     */
    private static function sizedRead(int $bytes): MockResponse
    {
        $envelope = static fn (string $text): string => (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['contents' => [
            ['uri' => 'ui://a/b', 'mimeType' => 'text/plain', 'text' => $text],
        ]]]);
        $body = $envelope(str_repeat('a', $bytes - strlen($envelope(''))));
        self::assertSame($bytes, strlen($body));

        return new MockResponse($body, ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * @param array{options: array<string, mixed>} $request
     */
    private static function raw(array $request): string
    {
        return (string) ($request['options']['body'] ?? '');
    }

    /**
     * @param array{options: array<string, mixed>} $request
     *
     * @return array<string, mixed>
     */
    private static function body(array $request): array
    {
        $body = json_decode((string) ($request['options']['body'] ?? ''), true);

        return is_array($body) ? $body : [];
    }
}
