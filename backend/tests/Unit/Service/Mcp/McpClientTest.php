<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Repository\ConfigRepository;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\McpOAuthState;
use App\Service\Mcp\McpOAuthTokenProvider;
use App\Service\OAuth\OAuthClient;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Outbound MCP client contract (plan 09 §3.2): Streamable HTTP session
 * handshake, JSON + SSE response framing, auth header injection, SSRF guard,
 * and graceful error surfaces.
 */
final class McpClientTest extends TestCase
{
    private EncryptionService $encryption;

    protected function setUp(): void
    {
        $this->encryption = new EncryptionService('test-secret', new NullLogger());
    }

    private function server(string $url = 'https://8.8.8.8/mcp', string $authHeader = '', string $token = ''): McpServerConfig
    {
        $server = new McpServerConfig();
        $server->setUserId(7)->setName('fixture')->setUrl($url);
        if ('' !== $authHeader) {
            $server->setAuthHeader($authHeader);
            $server->setDecryptedAuthToken($token, $this->encryption);
        }

        return $server;
    }

    private static function rpc(array $result, array $headers = []): MockResponse
    {
        return new MockResponse(
            (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]),
            ['http_code' => 200, 'response_headers' => array_merge(['content-type' => 'application/json'], $headers)],
        );
    }

    public function testListToolsRunsTheSessionHandshakeAndParsesTools(): void
    {
        $captured = [];
        $client = $this->client([
            self::rpc(['protocolVersion' => McpClient::PROTOCOL_VERSION], ['mcp-session-id' => 'sess-1']),
            new MockResponse('', ['http_code' => 202]), // initialized notification
            self::rpc(['tools' => [
                ['name' => 'search_customers', 'description' => 'Find CRM customers', 'inputSchema' => ['type' => 'object']],
                ['name' => 'broken-entry'],
            ]]),
            new MockResponse('', ['http_code' => 200]), // session DELETE
        ], $captured);

        $tools = $client->listTools($this->server());

        self::assertCount(2, $tools);
        self::assertSame('search_customers', $tools[0]['name']);
        self::assertSame('Find CRM customers', $tools[0]['description']);
        self::assertSame('broken-entry', $tools[1]['name']);

        // initialize → notification → tools/list → DELETE, session id forwarded.
        self::assertCount(4, $captured);
        self::assertSame('DELETE', $captured[3]['method']);
        $toolsListHeaders = implode("\n", $captured[2]['options']['headers'] ?? []);
        self::assertStringContainsString('Mcp-Session-Id: sess-1', $toolsListHeaders);
    }

    public function testListToolsFollowsTheNextCursor(): void
    {
        $captured = [];
        $client = $this->client([
            self::rpc(['protocolVersion' => McpClient::PROTOCOL_VERSION], ['mcp-session-id' => 'sess-1']),
            new MockResponse('', ['http_code' => 202]),
            self::rpc([
                'tools' => [['name' => 'createConfluenceContent', 'description' => '', 'inputSchema' => []]],
                'nextCursor' => 'page-2',
            ]),
            self::rpc([
                'tools' => [['name' => 'getConfluenceContent', 'description' => 'Open a page', 'inputSchema' => ['type' => 'object']]],
            ]),
            new MockResponse('', ['http_code' => 200]),
        ], $captured);

        $tools = $client->listTools($this->server());

        self::assertSame(['createConfluenceContent', 'getConfluenceContent'], array_column($tools, 'name'));
        $secondList = json_decode((string) ($captured[3]['options']['body'] ?? ''), true);
        self::assertSame('tools/list', $secondList['method']);
        self::assertSame('page-2', $secondList['params']['cursor']);
    }

    public function testCallToolSendsArgumentsAndReturnsContentBlocks(): void
    {
        $captured = [];
        $client = $this->client([
            self::rpc([], []),
            new MockResponse('', ['http_code' => 202]),
            self::rpc(['content' => [['type' => 'text', 'text' => 'result payload']], 'isError' => false]),
        ], $captured);

        $result = $client->callTool($this->server(), 'search_customers', ['query' => 'acme']);

        self::assertFalse($result['isError']);
        self::assertSame('result payload', $result['content'][0]['text']);

        $body = json_decode((string) $captured[2]['options']['body'], true);
        self::assertSame('tools/call', $body['method']);
        self::assertSame('search_customers', $body['params']['name']);
        self::assertSame(['query' => 'acme'], $body['params']['arguments']);
    }

    /** The admin field MCP_CLIENT_ENABLED: while it is off, no call leaves, whoever asks. */
    public function testWhileTheMcpClientIsOffNoCallLeaves(): void
    {
        $captured = [];
        $client = $this->client([], $captured, clientOn: false);

        try {
            $client->callTool($this->server(), 'search_customers', ['query' => 'acme']);
            self::fail('A call left while the MCP client is off.');
        } catch (McpClientException $e) {
            self::assertStringContainsString('turned off', $e->getMessage());
        }
        self::assertSame([], $captured, 'nothing reached the server');
    }

    public function testArgumentsThatDeleteNotionContentAreRefusedUnlessAPersonApprovedThem(): void
    {
        $captured = [];
        $client = $this->client([], $captured);
        $notion = $this->server('https://mcp.notion.com/mcp');
        $arguments = ['page_id' => 'p1', 'command' => 'replace_content'];

        try {
            $client->callTool($notion, 'notion-update-page', $arguments);
            self::fail('A deleting call must not leave without approval.');
        } catch (McpClientException $e) {
            self::assertStringContainsString('without your approval', $e->getMessage());
        }
        self::assertSame([], $captured, 'nothing was sent');

        $sent = [];
        $approved = $this->client([
            self::rpc([], []),
            new MockResponse('', ['http_code' => 202]),
            self::rpc(['content' => [['type' => 'text', 'text' => 'done']], 'isError' => false]),
        ], $sent);
        $result = $approved->callTool($notion, 'notion-update-page', $arguments, contentDeletionApproved: true);

        self::assertFalse($result['isError']);
        self::assertSame('tools/call', json_decode((string) $sent[2]['options']['body'], true)['method']);
    }

    public function testAToolTheOwnerBlockedNeverLeavesForAnyCaller(): void
    {
        $captured = [];
        $client = $this->client([], $captured);
        $server = $this->server()->setToolPolicy('{"v":1,"tools":{"search_customers":"block"}}');

        try {
            $client->callTool($server, 'search_customers', ['query' => 'acme'], contentDeletionApproved: true);
            self::fail('A blocked tool must not be called.');
        } catch (McpClientException $e) {
            self::assertStringContainsString('blocked in the permissions', $e->getMessage());
        }
        self::assertSame([], $captured, 'nothing was sent');
    }

    public function testAuthHeaderIsDecryptedAndSent(): void
    {
        $captured = [];
        $client = $this->client([
            self::rpc([]),
            new MockResponse('', ['http_code' => 202]),
            self::rpc(['tools' => []]),
        ], $captured);

        $client->listTools($this->server(authHeader: 'X-API-KEY', token: 'secret-key-123'));

        $initHeaders = implode("\n", $captured[0]['options']['headers'] ?? []);
        self::assertStringContainsString('X-API-KEY: secret-key-123', $initHeaders);
    }

    public function testSseFramedResponseIsParsed(): void
    {
        $sse = "event: message\ndata: "
            .json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => [['name' => 't1', 'description' => '', 'inputSchema' => []]]]])
            ."\n\n";
        $client = $this->client([
            self::rpc([]),
            new MockResponse('', ['http_code' => 202]),
            new MockResponse($sse, ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream']]),
        ]);

        $tools = $client->listTools($this->server());

        self::assertSame('t1', $tools[0]['name']);
    }

    public function testPrivateTargetIsBlockedBeforeAnyRequest(): void
    {
        $captured = [];
        $client = $this->client([], $captured);

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessageMatches('/not allowed/');

        try {
            $client->listTools($this->server(url: 'http://127.0.0.1/mcp'));
        } finally {
            self::assertSame([], $captured, 'no HTTP request may be made to a blocked target');
        }
    }

    public function testJsonRpcErrorSurfacesAsException(): void
    {
        $client = $this->client([
            new MockResponse(
                (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => 'Unknown tool']]),
                ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']],
            ),
        ]);

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessageMatches('/Unknown tool/');

        $client->listTools($this->server());
    }

    public function testRefusedArgumentsKeepTheirCodeAndTheFieldTheServerNamed(): void
    {
        $client = $this->client([
            self::rpc([], []),
            new MockResponse('', ['http_code' => 202]),
            new MockResponse(
                (string) json_encode(['jsonrpc' => '2.0', 'id' => 3, 'error' => ['code' => -32602, 'message' => 'Invalid params', 'data' => ['field' => 'limit', 'reason' => 'must be at most 100']]]),
                ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']],
            ),
        ]);

        try {
            $client->callTool($this->server(), 'search', ['limit' => 500]);
            self::fail('a refusal is an exception');
        } catch (McpClientException $e) {
            self::assertTrue($e->refusedArguments());
            self::assertSame('Invalid params: {"field":"limit","reason":"must be at most 100"}', $e->getMessage());
        }

        $failed = $this->client([
            new MockResponse(
                (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32603, 'message' => 'Internal error', 'data' => 'database down']]),
                ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']],
            ),
        ]);
        try {
            $failed->callTool($this->server(), 'search', []);
            self::fail('a server error is an exception');
        } catch (McpClientException $e) {
            self::assertFalse($e->refusedArguments());
            self::assertSame('MCP server error: Internal error: database down', $e->getMessage());
        }
    }

    public function testHttpErrorSurfacesAsException(): void
    {
        $client = $this->client([new MockResponse('', ['http_code' => 503])]);

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessageMatches('/HTTP 503/');

        $client->listTools($this->server());
    }

    public function testHttpErrorIncludesTheResponseBodyExcerpt(): void
    {
        $client = $this->client([
            new MockResponse(
                (string) json_encode(['error' => 'invalid_request_url', 'error_description' => 'Invalid request URL.']),
                ['http_code' => 400],
            ),
        ]);

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessageMatches('/HTTP 400 \(invalid_request_url: Invalid request URL\.\)/');

        $client->listTools($this->server());
    }

    public function testOauthModeSendsTheBearerAccessToken(): void
    {
        $captured = [];
        $encryption = $this->encryption;
        $server = $this->oauthServer($encryption, time() + 3600);
        $client = $this->client([
            self::rpc([]),
            new MockResponse('', ['http_code' => 202]),
            self::rpc(['tools' => []]),
        ], $captured, $this->tokenProvider($encryption, $server));

        $client->listTools($server);

        $initHeaders = implode("\n", $captured[0]['options']['headers'] ?? []);
        self::assertStringContainsString('Authorization: Bearer fresh-at', $initHeaders);
    }

    public function testOauth401RefreshesOnceAndRetries(): void
    {
        $captured = [];
        $encryption = $this->encryption;
        $server = $this->oauthServer($encryption, time() + 3600);
        $provider = $this->tokenProvider($encryption, $server, [
            new MockResponse((string) json_encode([
                'access_token' => 'rotated-at',
                'refresh_token' => 'rt',
                'expires_in' => 3600,
            ]), ['http_code' => 200]),
        ]);

        $client = $this->client([
            new MockResponse('{"error":"invalid_token"}', ['http_code' => 401]),
            self::rpc([]),
            new MockResponse('', ['http_code' => 202]),
            self::rpc(['tools' => [['name' => 'search', 'description' => '', 'inputSchema' => []]]]),
        ], $captured, $provider);

        $tools = $client->listTools($server);

        self::assertSame('search', $tools[0]['name']);
        self::assertSame('rotated-at', $server->getDecryptedOAuthState($encryption)->accessToken);
    }

    /**
     * @param list<MockResponse>                                                      $responses
     * @param list<array{method: string, url: string, options: array<string, mixed>}> $captured
     */
    private function client(array $responses, array &$captured = [], ?McpOAuthTokenProvider $tokens = null, bool $clientOn = true): McpClient
    {
        $factory = function (string $method, string $url, array $options) use (&$captured, &$responses): MockResponse {
            $captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $next = array_shift($responses);

            return $next ?? new MockResponse('', ['http_code' => 202]);
        };

        $configRepo = $this->createMock(ConfigRepository::class);
        $configRepo->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => McpClientConfig::KEY_CLIENT_ENABLED === $key ? ($clientOn ? '1' : '0') : null);

        return new McpClient(
            new MockHttpClient($factory),
            new SsrfGuard(),
            $this->encryption,
            new McpClientConfig($configRepo),
            new NullLogger(),
            $tokens,
        );
    }

    /**
     * @param list<MockResponse> $refreshResponses
     */
    private function tokenProvider(EncryptionService $encryption, McpServerConfig $server, array $refreshResponses = []): McpOAuthTokenProvider
    {
        $configRepo = $this->createMock(ConfigRepository::class);
        $configRepo->method('getValue')->willReturn('1');
        $repo = $this->createStub(McpServerConfigRepository::class);
        $repo->method('storeOAuthStateAt')->willReturnCallback(
            static function (McpServerConfig $server, string $url, string $encrypted): bool {
                (new \ReflectionProperty(McpServerConfig::class, 'oauth'))->setValue($server, $encrypted);

                return true;
            }
        );

        return new McpOAuthTokenProvider(
            new McpClientConfig($configRepo),
            new OAuthClient(new MockHttpClient($refreshResponses), new NullLogger()),
            $encryption,
            $repo,
            new ArrayAdapter(),
            new NullLogger(),
            'https://web.synaplan.com',
        );
    }

    private function oauthServer(EncryptionService $encryption, int $expiresAt): McpServerConfig
    {
        $server = new McpServerConfig();
        $server->setUserId(7)->setName('Notion')->setUrl('https://8.8.8.8/mcp');
        $server->setAuthMode(McpServerConfig::AUTH_MODE_OAUTH);
        $server->setDecryptedOAuthState(new McpOAuthState(
            authorizationEndpoint: 'https://mcp.notion.com/authorize',
            tokenEndpoint: 'https://mcp.notion.com/token',
            clientId: 'cid',
            accessToken: 'fresh-at',
            refreshToken: 'rt',
            expiresAt: $expiresAt,
            status: McpOAuthState::STATUS_CONNECTED,
        ), $encryption);
        $ref = new \ReflectionProperty(McpServerConfig::class, 'id');
        $ref->setValue($server, 3);

        return $server;
    }
}
