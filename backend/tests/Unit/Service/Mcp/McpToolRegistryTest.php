<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Repository\ConfigRepository;
use App\Repository\McpServerConfigRepository;
use App\Service\Auth\OidcRequestToken;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\OidcCloudMcp;
use App\Service\PlatformLink\OidcCloud;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Tool-discovery cache contract: planning must never pay a live tools/list
 * round-trip twice within the TTL, and discovery failures must degrade to an
 * empty catalog instead of breaking the turn.
 */
final class McpToolRegistryTest extends TestCase
{
    private int $httpCalls = 0;

    private function registry(callable $responseFactory, ?McpServerConfigRepository $servers = null): McpToolRegistry
    {
        $configRepo = $this->createMock(ConfigRepository::class);
        $configRepo->method('getValue')->willReturn(null);

        $client = new McpClient(
            new MockHttpClient(function (string $method, string $url, array $options) use ($responseFactory): MockResponse {
                ++$this->httpCalls;

                return $responseFactory($method, $url, $options);
            }),
            new SsrfGuard(),
            new EncryptionService('test-secret', new NullLogger()),
            new McpClientConfig($configRepo),
            new NullLogger(),
        );

        return new McpToolRegistry(
            $client,
            $servers ?? $this->createMock(McpServerConfigRepository::class),
            new ArrayAdapter(),
            new NullLogger(),
        );
    }

    private function server(): McpServerConfig
    {
        $server = new McpServerConfig();
        $server->setUserId(7)->setName('fixture')->setUrl('https://8.8.8.8/mcp');
        $ref = new \ReflectionProperty($server, 'id');
        $ref->setValue($server, 42);

        return $server;
    }

    private function happySession(): callable
    {
        return function (string $method, string $url, array $options): MockResponse {
            $body = json_decode((string) ($options['body'] ?? ''), true);
            $rpcMethod = is_array($body) ? ($body['method'] ?? '') : '';

            if ('tools/list' === $rpcMethod) {
                return new MockResponse(
                    (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [
                        ['name' => 'lookup', 'description' => 'Look something up', 'inputSchema' => []],
                    ]]]),
                    ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']],
                );
            }

            return new MockResponse(
                (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => []]),
                ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']],
            );
        };
    }

    public function testToolsAreCachedAcrossCallsWithinTheTtl(): void
    {
        $registry = $this->registry($this->happySession());
        $server = $this->server();

        $first = $registry->toolsFor($server);
        $callsAfterFirst = $this->httpCalls;
        $second = $registry->toolsFor($server);

        self::assertSame('lookup', $first[0]['name']);
        self::assertSame($first, $second);
        self::assertSame($callsAfterFirst, $this->httpCalls, 'second lookup must be served from cache');
    }

    /**
     * The sorter hint reads the cache only: cold ⇒ null and no HTTP, warm
     * (primed by a planned turn or the Settings test) ⇒ the cached tools
     * without another round-trip.
     */
    public function testCachedToolsForNeverDiscoversAndServesAPrimedEntry(): void
    {
        $registry = $this->registry($this->happySession());
        $server = $this->server();

        self::assertNull($registry->cachedToolsFor($server), 'cold cache yields null');
        self::assertSame(0, $this->httpCalls, 'a cold read must not trigger discovery');

        $discovered = $registry->toolsFor($server);
        $callsAfterDiscovery = $this->httpCalls;
        self::assertGreaterThan(0, $callsAfterDiscovery);

        self::assertSame($discovered, $registry->cachedToolsFor($server));
        self::assertSame('lookup', $registry->cachedToolsFor($server)[0]['name'] ?? null);
        self::assertSame($callsAfterDiscovery, $this->httpCalls, 'the cache-only read must not call the server');
    }

    public function testCachedToolsForIsNullWhenThePoolCannotBeInspected(): void
    {
        // A CacheInterface that is not a PSR-6 pool has no "is this cached?"
        // answer — the hint then renders names only instead of discovering.
        $contractOnly = new class implements \Symfony\Contracts\Cache\CacheInterface {
            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                return $callback(new \Symfony\Component\Cache\CacheItem(), true);
            }

            public function delete(string $key): bool
            {
                return true;
            }
        };
        $registry = new McpToolRegistry(
            $this->createMock(McpClient::class),
            $this->createMock(McpServerConfigRepository::class),
            $contractOnly,
            new NullLogger(),
        );

        self::assertNull($registry->cachedToolsFor($this->server()));
    }

    public function testDiscoveryFailureDegradesToEmptyList(): void
    {
        $registry = $this->registry(
            static fn (): MockResponse => new MockResponse('', ['http_code' => 500]),
        );

        self::assertSame([], $registry->toolsFor($this->server()));
    }

    public function testRefreshPropagatesTheErrorForTheSettingsUi(): void
    {
        $registry = $this->registry(
            static fn (): MockResponse => new MockResponse('', ['http_code' => 503]),
        );

        $this->expectException(McpClientException::class);
        $registry->refresh($this->server());
    }

    public function testCatalogForUserListsEnabledServersWithTheirTools(): void
    {
        $servers = $this->createMock(McpServerConfigRepository::class);
        $servers->expects(self::any())->method('findEnabledByUser')->with(7)->willReturn([$this->server()]);

        $registry = $this->registry($this->happySession(), $servers);
        $catalog = $registry->catalogForUser(7);

        self::assertCount(1, $catalog);
        self::assertSame(42, $catalog[0]['server']->getId());
        self::assertSame('lookup', $catalog[0]['tools'][0]['name']);
    }

    public function testTheBuiltInCloudServerIsOfferedOnlyWithItsOwnersSignIn(): void
    {
        $url = 'http://10.1.2.3:8090/mcp';
        $builtIn = (new McpServerConfig())->setUserId(7)->setName('OpenCloud')->setUrl($url)->setAuthMode(McpServerConfig::AUTH_MODE_OIDC);
        (new \ReflectionProperty($builtIn, 'id'))->setValue($builtIn, 43);
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findEnabledByUser')->willReturn([$builtIn]);

        $registryWith = function (?string $token) use ($servers, $url): McpToolRegistry {
            $tokens = $this->createStub(OidcRequestToken::class);
            $tokens->method('accessTokenFor')->willReturn($token);
            $cloudMcp = new OidcCloudMcp(
                new OidcCloud('opencloud', 'https://cloud.example.com', 'synaplan-opencloud'),
                new SsrfGuard(),
                $tokens,
                $url,
            );
            $configRepo = $this->createStub(ConfigRepository::class);
            $configRepo->method('getValue')->willReturn(null);
            $http = new MockHttpClient(function (string $method, string $target, array $options): MockResponse {
                ++$this->httpCalls;

                return ($this->happySession())($method, $target, $options);
            });
            $client = new McpClient($http, new SsrfGuard(), new EncryptionService('test-secret', new NullLogger()), new McpClientConfig($configRepo), new NullLogger(), null, null, $cloudMcp, $http);

            return new McpToolRegistry($client, $servers, new ArrayAdapter(), new NullLogger(), oidcCloud: $cloudMcp);
        };

        // A background run: the server is not in the catalog, the sorter is
        // not told about it, and nothing is sent.
        self::assertSame([], $registryWith(null)->catalogForUser(7));
        self::assertSame([], $registryWith(null)->availableServersFor(7));
        self::assertSame(0, $this->httpCalls);

        self::assertSame([$builtIn], $registryWith('idp-token')->availableServersFor(7));
        self::assertSame(0, $this->httpCalls, 'the servers that can be used are known without asking one');
        $catalog = $registryWith('idp-token')->catalogForUser(7);
        self::assertCount(1, $catalog);
        self::assertSame($builtIn, $catalog[0]['server']);
        self::assertSame('lookup', $catalog[0]['tools'][0]['name']);
    }
}
