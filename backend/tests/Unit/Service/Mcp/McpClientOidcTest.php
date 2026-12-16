<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Repository\ConfigRepository;
use App\Service\Auth\OidcRequestToken;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\OidcCloudMcp;
use App\Service\PlatformLink\OidcCloud;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The built-in server of the paired cloud: called at the operator's address
 * (private network included) with the owner's identity provider token, and
 * with nothing else when that token is missing. A server a person added
 * keeps the address guard.
 */
final class McpClientOidcTest extends TestCase
{
    private const URL = 'http://10.1.2.3:8090/mcp';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $operatorCalls = [];

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $guardedCalls = [];

    public function testTheBuiltInServerIsCalledInThePrivateNetworkWithTheOwnersToken(): void
    {
        $client = $this->client([
            self::rpc(['protocolVersion' => McpClient::PROTOCOL_VERSION]),
            new MockResponse('', ['http_code' => 202]),
            self::rpc(['tools' => [['name' => 'list_spaces', 'description' => 'Spaces', 'inputSchema' => ['type' => 'object']]]]),
        ], ['idp-token']);

        $tools = $client->listTools(self::server());

        self::assertSame('list_spaces', $tools[0]['name']);
        self::assertSame([], $this->guardedCalls);
        self::assertCount(3, $this->operatorCalls);
        foreach ($this->operatorCalls as $call) {
            self::assertSame(self::URL, $call['url']);
            self::assertStringContainsString('Authorization: Bearer idp-token', implode("\n", $call['options']['headers'] ?? []));
            self::assertSame(0, $call['options']['max_redirects'] ?? null);
        }
    }

    public function testWithoutASignInNothingIsSent(): void
    {
        $client = $this->client([], [null]);

        try {
            $client->callTool(self::server(), 'list_spaces', []);
            self::fail('A call without the sign-in must be refused');
        } catch (McpClientException $e) {
            self::assertStringContainsString('Sign in again', $e->getMessage());
        }
        self::assertSame([], $this->operatorCalls);
        self::assertSame([], $this->guardedCalls);
    }

    public function testARefusedTokenIsRenewedOnceAndTheCallRepeated(): void
    {
        $client = $this->client([
            new MockResponse('{"error":"invalid_token"}', ['http_code' => 401]),
            self::rpc(['protocolVersion' => McpClient::PROTOCOL_VERSION]),
            new MockResponse('', ['http_code' => 202]),
            self::rpc(['content' => [['type' => 'text', 'text' => 'Personal, Marketing']]]),
        ], ['stale-token', 'fresh-token']);

        $result = $client->callTool(self::server(), 'list_spaces', []);

        self::assertSame('Personal, Marketing', $result['content'][0]['text']);
        self::assertStringContainsString('Bearer stale-token', implode("\n", $this->operatorCalls[0]['options']['headers'] ?? []));
        self::assertStringContainsString('Bearer fresh-token', implode("\n", $this->operatorCalls[3]['options']['headers'] ?? []));
    }

    public function testATokenRefusedTwiceAsksToSignInAgain(): void
    {
        $client = $this->client([
            new MockResponse('', ['http_code' => 401]),
            new MockResponse('', ['http_code' => 401]),
        ], ['stale-token', 'fresh-token']);

        try {
            $client->listTools(self::server());
            self::fail('A token refused twice must end the call');
        } catch (McpClientException $e) {
            self::assertSame(401, $e->httpStatus);
            self::assertStringContainsString('Sign in again', $e->getMessage());
            self::assertStringNotContainsString('fresh-token', $e->getMessage());
        }
        self::assertCount(2, $this->operatorCalls);
    }

    public function testABuiltInRowAtAnotherAddressIsNotCalled(): void
    {
        $client = $this->client([], ['idp-token']);

        $this->expectException(McpClientException::class);
        try {
            $client->listTools(self::server('http://10.1.2.4:8090/mcp'));
        } finally {
            self::assertSame([], $this->operatorCalls);
            self::assertSame([], $this->guardedCalls);
        }
    }

    public function testAServerAPersonAddedAtTheSameAddressStaysRefused(): void
    {
        $client = $this->client([], ['idp-token']);
        $own = (new McpServerConfig())->setUserId(7)->setName('mine')->setUrl(self::URL)->setAuthMode(McpServerConfig::AUTH_MODE_NONE);

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('not allowed');
        try {
            $client->listTools($own);
        } finally {
            self::assertSame([], $this->operatorCalls);
            self::assertSame([], $this->guardedCalls);
        }
    }

    /**
     * @param list<MockResponse> $responses the operator client's answers, in order
     * @param list<string|null>  $tokens    what the request hands out, call by call
     */
    private function client(array $responses, array $tokens): McpClient
    {
        $operator = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->operatorCalls[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? new MockResponse('', ['http_code' => 202]);
        });
        $guarded = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->guardedCalls[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('', ['http_code' => 500]);
        });

        $requestTokens = $this->createStub(OidcRequestToken::class);
        $requestTokens->method('accessTokenFor')->willReturnCallback(static function () use (&$tokens): ?string {
            return array_shift($tokens);
        });

        $configRepo = $this->createStub(ConfigRepository::class);
        $configRepo->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => McpClientConfig::KEY_CLIENT_ENABLED === $key ? '1' : null);

        return new McpClient(
            $guarded,
            new SsrfGuard(),
            new EncryptionService('test-secret', new NullLogger()),
            new McpClientConfig($configRepo),
            new NullLogger(),
            null,
            null,
            new OidcCloudMcp(new OidcCloud('opencloud', 'https://cloud.example.com', 'synaplan-opencloud'), new SsrfGuard(), $requestTokens, self::URL),
            $operator,
        );
    }

    private static function server(string $url = self::URL): McpServerConfig
    {
        return (new McpServerConfig())->setUserId(7)->setName('OpenCloud')->setUrl($url)->setAuthMode(McpServerConfig::AUTH_MODE_OIDC);
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function rpc(array $result): MockResponse
    {
        return new MockResponse(
            (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]),
            ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']],
        );
    }
}
