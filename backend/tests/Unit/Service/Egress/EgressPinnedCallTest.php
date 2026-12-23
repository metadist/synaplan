<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Egress;

use App\AI\Catalog\ProviderCatalog;
use App\Service\Egress\EgressCache;
use App\Service\Egress\EgressCall;
use App\Service\Egress\EgressConfig;
use App\Service\Egress\EgressDirectory;
use App\Service\Egress\EgressHttpClient;
use App\Service\Egress\EgressMetrics;
use App\Service\Egress\EgressMode;
use App\Service\Egress\EgressPolicy;
use App\Service\Egress\EgressRefusedException;
use App\Service\Egress\EgressTypedUrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A request the caller pinned to an address it checked (an OIDC partner's
 * key, token or userinfo address on another host than its issuer) keeps
 * that address behind a proxy, which would otherwise resolve the host
 * again. Unlike a typed URL, the allowlist still decides its host.
 */
final class EgressPinnedCallTest extends TestCase
{
    private const HOST = 'keys.partner-cdn.example';
    private const CHECKED = '93.184.215.14';

    private static ?ProviderCatalog $catalog = null;

    protected function tearDown(): void
    {
        putenv('EGRESS_PROXY');
        putenv('EGRESS_GATEWAY');
        EgressConfig::setModeOverride(null);
        EgressConfig::setAllowOverride(null);
    }

    /**
     * @return iterable<string, array{EgressMode}>
     */
    public static function modes(): iterable
    {
        yield 'off' => [EgressMode::Off];
        yield 'report' => [EgressMode::Report];
        yield 'enforce' => [EgressMode::Enforce];
    }

    #[DataProvider('modes')]
    public function testBehindAProxyItConnectsToTheCheckedAddressInEveryMode(EgressMode $mode): void
    {
        $seen = [];
        $client = $this->client($mode, $seen, ['10.20.0.7']);
        putenv('EGRESS_PROXY=http://127.0.0.1:9');

        $client->request('GET', 'https://'.self::HOST.'/certs', $this->pinned())->getStatusCode();

        self::assertCount(1, $seen);
        self::assertSame([self::HOST.':443:'.self::CHECKED.':443'], $seen[0]['extra']['curl'][\CURLOPT_CONNECT_TO] ?? null, 'The proxy is told the checked address, not the name.');
        self::assertArrayNotHasKey(EgressCall::PINNED, $seen[0]['extra'] ?? [], 'The marker stays inside the egress client.');
    }

    #[DataProvider('modes')]
    public function testWithoutAProxyItKeepsItsResolvePin(EgressMode $mode): void
    {
        $seen = [];
        $client = $this->client($mode, $seen);

        $client->request('GET', 'https://'.self::HOST.'/certs', $this->pinned())->getStatusCode();

        self::assertCount(1, $seen);
        self::assertArrayNotHasKey(\CURLOPT_CONNECT_TO, $seen[0]['extra']['curl'] ?? []);
        self::assertSame(self::CHECKED, $seen[0]['resolve'][self::HOST] ?? null);
    }

    public function testTheAllowlistStillDecidesItsHost(): void
    {
        $seen = [];
        $client = $this->client(EgressMode::Enforce, $seen, allow: []);

        try {
            $client->request('GET', 'https://'.self::HOST.'/certs', $this->pinned());
            self::fail('A pinned request is not a typed URL and must not pass the allowlist.');
        } catch (EgressRefusedException $e) {
            self::assertSame(self::HOST.':443', $e->destination->label());
        }
        self::assertSame([], $seen);
    }

    #[DataProvider('modes')]
    public function testItFollowsNoRedirect(EgressMode $mode): void
    {
        $seen = [];
        $client = $this->client($mode, $seen, response: new MockResponse('', [
            'http_code' => 302,
            'response_headers' => ['Location: https://'.self::HOST.'/elsewhere'],
        ]));

        $response = $client->request('GET', 'https://'.self::HOST.'/certs', ['max_redirects' => 5] + $this->pinned());

        self::assertSame(302, $response->getStatusCode(), 'A redirect would leave the checked address.');
        self::assertCount(1, $seen);
        self::assertSame(0, $seen[0]['max_redirects']);
    }

    public function testBehindAProxyWithoutACheckedAddressItIsRefused(): void
    {
        $seen = [];
        $client = $this->client(EgressMode::Off, $seen);
        putenv('EGRESS_PROXY=http://127.0.0.1:9');

        try {
            $client->request('GET', 'https://'.self::HOST.'/certs', EgressCall::pinned(['max_redirects' => 0]));
            self::fail('A pinned request behind a proxy needs its address.');
        } catch (EgressRefusedException $e) {
            self::assertSame(self::HOST.':443', $e->destination->label());
        }
        self::assertSame([], $seen);
    }

    public function testBehindTheGatewayItSendsAOneRequestGrantForTheCheckedAddress(): void
    {
        $seen = [];
        $cache = new class implements EgressCache {
            /** @var array<string, string> */
            public array $grants = [];

            public function put(string $key, string $value, int $ttlSeconds): bool
            {
                if (str_starts_with($key, 'egress:grant:')) {
                    $this->grants[substr($key, \strlen('egress:grant:'))] = $value;
                }

                return true;
            }
        };
        putenv('EGRESS_PROXY=http://egress:3128');
        putenv('EGRESS_GATEWAY=1');
        $client = $this->client(EgressMode::Report, $seen, directory: new EgressDirectory($cache));

        $client->request('GET', 'https://'.self::HOST.'/certs', $this->pinned())->getStatusCode();

        self::assertCount(1, $cache->grants);
        $id = (string) array_key_first($cache->grants);
        $grant = json_decode($cache->grants[$id], true);
        self::assertIsArray($grant);
        self::assertSame(self::HOST, $grant['host'] ?? null);
        self::assertSame([self::CHECKED], $grant['ips'] ?? null, 'The gateway dials the checked address.');
        self::assertContains('Proxy-Authorization: Bearer '.$id, $seen[0]['extra']['curl'][\CURLOPT_PROXYHEADER] ?? []);
    }

    public function testARequestWithoutTheMarkerIsUnchangedInOffMode(): void
    {
        $seen = [];
        $client = $this->client(EgressMode::Off, $seen);
        putenv('EGRESS_PROXY=http://127.0.0.1:9');

        $client->request('GET', 'https://'.self::HOST.'/certs', ['max_redirects' => 3, 'resolve' => [self::HOST => self::CHECKED]])->getStatusCode();

        self::assertSame(3, $seen[0]['max_redirects']);
        self::assertArrayNotHasKey(\CURLOPT_CONNECT_TO, $seen[0]['extra']['curl'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    private function pinned(): array
    {
        return EgressCall::pinned(['max_redirects' => 0, 'resolve' => [self::HOST => self::CHECKED]]);
    }

    /**
     * @param list<array<string, mixed>> $seen      options of every request that reached the transport
     * @param list<string>               $guardPins what the typed URL guard would pin; a pinned request uses its own
     * @param list<string>               $allow     the administrator's allowlist
     */
    private function client(
        EgressMode $mode,
        array &$seen,
        array $guardPins = [],
        array $allow = [self::HOST],
        ?MockResponse $response = null,
        ?EgressDirectory $directory = null,
    ): EgressHttpClient {
        $inner = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen, $response): MockResponse {
            $seen[] = ['url' => $url] + $options;

            return $response ?? new MockResponse('{"keys":[]}');
        });
        EgressConfig::setModeOverride($mode);
        EgressConfig::setAllowOverride($allow);
        $config = new EgressConfig();
        $guard = new class($guardPins) implements EgressTypedUrlGuard {
            /**
             * @param list<string> $pins
             */
            public function __construct(private readonly array $pins)
            {
            }

            public function allows(string $url): bool
            {
                return true;
            }

            public function pins(string $host): array
            {
                return $this->pins;
            }
        };

        return new EgressHttpClient($inner, new EgressPolicy($config, $guard, self::$catalog ??= ProviderCatalog::builtIn()), $config, $guard, new EgressMetrics(), null, null, $directory);
    }
}
