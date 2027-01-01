<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\EventSubscriber\ClientAddressSubscriber;
use App\Repository\ConfigRepository;
use App\Service\Auth\SignupAnomalyAlert;
use App\Service\Auth\SignupBlockedException;
use App\Service\Auth\SignupGuard;
use App\Service\Auth\SignupPauseSwitch;
use App\Service\Http\ClientAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class ClientAddressTest extends TestCase
{
    private const CLOUDFLARE_RANGE = '172.64.0.0/13';

    /** @var list<string> */
    private array $previousProxies;

    private int $previousHeaderSet;

    private ?string $previousPause = null;

    protected function setUp(): void
    {
        $this->previousProxies = Request::getTrustedProxies();
        $this->previousHeaderSet = Request::getTrustedHeaderSet();
        $this->previousPause = $_ENV[SignupPauseSwitch::ENV_VAR] ?? null;
        unset($_ENV[SignupPauseSwitch::ENV_VAR]);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies($this->previousProxies, $this->previousHeaderSet);
        if (null === $this->previousPause) {
            unset($_ENV[SignupPauseSwitch::ENV_VAR]);
        } else {
            $_ENV[SignupPauseSwitch::ENV_VAR] = $this->previousPause;
        }
    }

    public function testTrustedProxyIsolatesOneAddressFromTheNext(): void
    {
        $this->trustProxy();
        $guard = $this->guard(perIp: 2, global: 100);

        $guard->assertAllowed(ClientAddress::resolve($this->forwarded('203.0.113.10')));
        $guard->assertAllowed(ClientAddress::resolve($this->forwarded('203.0.113.10')));
        $guard->assertAllowed(ClientAddress::resolve($this->forwarded('203.0.113.20')));

        try {
            $guard->assertAllowed(ClientAddress::resolve($this->forwarded('203.0.113.10')));
            $this->fail('The third sign-up from address A must be refused while address B still has room');
        } catch (SignupBlockedException $e) {
            $this->assertSame(SignupBlockedException::CODE_RATE_LIMITED, $e->getReasonCode());
        }

        $guard->assertAllowed(ClientAddress::resolve($this->forwarded('203.0.113.20')));
    }

    public function testUntrustedHopIgnoresForwardedHeaders(): void
    {
        $this->trustProxy();
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.9']);
        $request->headers->set('X-Forwarded-For', '203.0.113.10');
        $request->headers->set('CF-Connecting-IP', '203.0.113.10');

        $this->assertSame('198.51.100.9', ClientAddress::resolve($request));
    }

    /**
     * Where a proxy the deployment did not name may stand in front, every
     * visitor has its address.
     *
     * @param list<string>          $trusted
     * @param array<string, string> $headers
     */
    #[DataProvider('visitors')]
    public function testItKnowsWhetherAnAddressIsTheVisitorsOwn(array $trusted, string $remote, array $headers, bool $expected): void
    {
        Request::setTrustedProxies($trusted, Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => $remote]);
        $request->headers->add($headers);
        ClientAddress::align($request);

        $this->assertSame($expected, ClientAddress::isVisitors($request));
    }

    /** @return iterable<string, array{list<string>, string, array<string, string>, bool}> */
    public static function visitors(): iterable
    {
        $visitor = '93.184.216.34';
        $proxy = '81.2.69.160';
        $edge = '104.16.1.1';
        $edges = '104.16.0.0/13';

        yield 'nothing stands in front' => [[], $visitor, [], true];
        yield 'an IPv6 connection' => [[], '2a02:8108:1::5', [], true];
        yield 'an unknown proxy names the visitor' => [[], $proxy, ['X-Forwarded-For' => $visitor], false];
        yield 'with Forwarded' => [[], $proxy, ['Forwarded' => 'by=203.0.113.43;for="[2a02:8108:1::5]:4711";proto=https'], false];
        yield 'with Forwarded, hiding the name' => [[], $proxy, ['Forwarded' => 'for=_hidden'], false];
        yield 'with X-Real-IP' => [[], $proxy, ['X-Real-IP' => $visitor], false];
        yield 'Cloudflare that nobody named' => [[], $edge, ['CF-Connecting-IP' => $visitor], false];
        yield 'a header that names nobody else' => [[], $visitor, ['X-Forwarded-For' => '::ffff:'.$visitor], true];
        yield 'a header without an address' => [[], $visitor, ['X-Forwarded-For' => 'unknown'], false];
        yield 'an empty header' => [[], $visitor, ['X-Forwarded-For' => ' , '], true];
        yield 'a proxy on the same host without a header' => [[], '127.0.0.1', [], false];
        yield 'the network of Docker' => [[], '172.18.0.1', [], false];
        yield 'a private IPv6 address' => [[], 'fd00::1', [], false];
        yield 'a private address written as IPv6' => [[], '::ffff:10.0.0.8', [], false];
        yield 'a known proxy names the visitor' => [['10.0.0.8'], '10.0.0.8', ['X-Forwarded-For' => $visitor], true];
        yield 'a known proxy names a visitor in the office' => [['10.0.0.8'], '10.0.0.8', ['X-Forwarded-For' => '192.168.1.20'], true];
        yield 'a known proxy names nobody' => [['10.0.0.8'], '10.0.0.8', [], false];
        yield 'an unknown proxy in front of the known one' => [['10.0.0.8'], '10.0.0.8', ['X-Forwarded-For' => $visitor.', '.$proxy], false];
        yield 'two known proxies, and the inner one names the outer' => [['10.0.0.8', $edges], '10.0.0.8', ['X-Forwarded-For' => $visitor.', '.$edge, 'X-Real-IP' => $edge], true];
        yield 'the production image, opened directly' => [['127.0.0.1'], '127.0.0.1', ['X-Forwarded-For' => ','.$visitor], true];
        yield 'the production image behind the network of Docker' => [['127.0.0.1'], '127.0.0.1', ['X-Forwarded-For' => ',172.18.0.1'], false];
        yield 'the production image behind an unknown proxy' => [['127.0.0.1'], '127.0.0.1', ['X-Forwarded-For' => $visitor.',10.0.0.8'], false];
        yield 'the production image behind a known proxy' => [['10.0.0.8', '127.0.0.1'], '127.0.0.1', ['X-Forwarded-For' => $visitor.',10.0.0.8'], true];
        yield 'the same, with a visitor in the office' => [['10.0.0.8', '127.0.0.1'], '127.0.0.1', ['X-Forwarded-For' => '192.168.1.20,10.0.0.8'], true];
        yield 'the same, with all private addresses named' => [['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.1'], '127.0.0.1', ['X-Forwarded-For' => '192.168.1.20,172.18.0.1'], true];
        yield 'Cloudflare that the operator named' => [['10.0.0.8', $edges], '10.0.0.8', ['X-Forwarded-For' => $visitor.', '.$edge, 'CF-Connecting-IP' => $visitor], true];
    }

    public function testTrustedCloudflareHeaderWinsOverASpoofedForwardedFor(): void
    {
        $this->trustCloudflareProxy();
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '10.0.0.8']);
        $request->headers->set('X-Forwarded-For', '198.51.100.50, 104.16.1.1');
        $request->headers->set('CF-Connecting-IP', '203.0.113.10');

        $this->assertSame('203.0.113.10', ClientAddress::resolve($request));
    }

    public function testLocalTrustedProxyIgnoresASpoofedCloudflareHeader(): void
    {
        $this->trustProxy();
        $request = $this->forwarded('203.0.113.10');
        $request->headers->set('CF-Connecting-IP', '198.51.100.99');

        ClientAddress::align($request);

        $this->assertSame('203.0.113.10', $request->getClientIp());
        $this->assertSame('203.0.113.10', ClientAddress::resolve($request));
    }

    public function testUntrustedCloudflarePeerBehindLocalProxyCannotSpoofConnectingIp(): void
    {
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $request->headers->set('X-Forwarded-For', '104.16.1.1');
        $request->headers->set('CF-Connecting-IP', '198.51.100.99');

        ClientAddress::align($request);

        $this->assertSame('104.16.1.1', $request->getClientIp());
        $this->assertSame('104.16.1.1', ClientAddress::resolve($request));
    }

    public function testCloudflareAddressLeftOfTheRealClientDoesNotCount(): void
    {
        Request::setTrustedProxies(['127.0.0.1', '104.16.0.0/13'], Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $request->headers->set('X-Forwarded-For', '104.16.1.1, 203.0.113.10');
        $request->headers->set('CF-Connecting-IP', '198.51.100.99');

        ClientAddress::align($request);

        $this->assertSame('203.0.113.10', $request->getClientIp());
        $this->assertSame('203.0.113.10', ClientAddress::resolve($request));
    }

    public function testACloudflareListIsIgnored(): void
    {
        $this->trustCloudflareProxy();
        $request = $this->forwarded('203.0.113.10, 104.16.1.1');
        $request->headers->set('CF-Connecting-IP', '203.0.113.10, 203.0.113.11');

        $this->assertSame('203.0.113.10', ClientAddress::resolve($request));
    }

    public function testACloudflareHeaderNamingATrustedProxyIsIgnored(): void
    {
        Request::setTrustedProxies(['10.0.0.8', '127.0.0.1', '104.16.0.0/13'], Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $request->headers->set('X-Forwarded-For', '203.0.113.10, 104.16.1.1, 10.0.0.8');
        $request->headers->set('CF-Connecting-IP', '10.0.0.8');

        ClientAddress::align($request);

        $this->assertSame('203.0.113.10', $request->getClientIp());
        $this->assertSame('203.0.113.10', ClientAddress::resolve($request));
    }

    public function testAlignDoesNotCreateAConflictingForwardedHeader(): void
    {
        Request::setTrustedProxies(['10.0.0.8', '104.16.0.0/13'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_FORWARDED);
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '10.0.0.8']);
        $request->headers->set('X-Forwarded-For', '104.16.1.1');
        $request->headers->set('Forwarded', 'for=104.16.1.1');
        $request->headers->set('CF-Connecting-IP', '203.0.113.10');

        ClientAddress::align($request);

        $this->assertSame('203.0.113.10', $request->getClientIp());
        $this->assertSame('203.0.113.10', ClientAddress::resolve($request));
    }

    public function testTrustedCloudflareIpv6HopUsesTheConnectingHeader(): void
    {
        $this->trustCloudflareProxy();
        $request = $this->forwarded('2606:4700:4700::1111');
        $request->headers->set('CF-Connecting-IP', '2001:db8::10');

        $this->assertSame('2001:db8::10', ClientAddress::resolve($request));
    }

    public function testCameThroughTrustedCloudflareAcrossMultiHopProductionChain(): void
    {
        Request::setTrustedProxies(
            ['127.0.0.1', '172.30.10.2', '167.235.106.98/32', '104.16.0.0/13'],
            Request::HEADER_X_FORWARDED_FOR,
        );
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $request->headers->set('X-Forwarded-For', '203.0.113.10, 104.16.1.1, 167.235.106.98, 172.30.10.2');
        $request->headers->set('CF-Connecting-IP', '203.0.113.10');

        ClientAddress::align($request);

        $this->assertSame('203.0.113.10', $request->getClientIp());
        $this->assertTrue(ClientAddress::cameThroughTrustedCloudflare($request));
    }

    public function testACloudflarePeerIsNotSkippedAsOurHop(): void
    {
        Request::setTrustedProxies(['104.16.0.0/13'], Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '104.16.1.1']);
        $request->headers->set('X-Forwarded-For', '203.0.113.10');
        $request->headers->set('CF-Connecting-IP', '203.0.113.10');

        ClientAddress::align($request);

        $this->assertTrue(ClientAddress::cameThroughTrustedCloudflare($request));
    }

    public function testUntrustedCloudflareRangeBehindATrustedProxyDoesNotOpenTheEdge(): void
    {
        $this->trustProxy();
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '10.0.0.8']);
        $request->headers->set('X-Forwarded-For', '203.0.113.10, 104.16.1.1');
        $request->headers->set('CF-Connecting-IP', '203.0.113.10');

        ClientAddress::align($request);

        $this->assertFalse(ClientAddress::cameThroughTrustedCloudflare($request));
    }

    public function testACloudflareAddressLeftOfAStrangerOrMalformedTokenDoesNotOpenTheEdge(): void
    {
        Request::setTrustedProxies(
            ['127.0.0.1', '172.30.10.2', '167.235.106.98/32', '104.16.0.0/13'],
            Request::HEADER_X_FORWARDED_FOR,
        );
        $stranger = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $stranger->headers->set('X-Forwarded-For', '203.0.113.10, 104.16.1.1, 198.51.100.9, 167.235.106.98, 172.30.10.2');
        $stranger->headers->set('CF-Connecting-IP', '203.0.113.10');
        ClientAddress::align($stranger);
        $this->assertFalse(ClientAddress::cameThroughTrustedCloudflare($stranger));

        $malformed = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $malformed->headers->set('X-Forwarded-For', '104.16.1.1, unknown, 172.30.10.2');
        $this->assertFalse(ClientAddress::cameThroughTrustedCloudflare($malformed));
    }

    public function testAnUntrustedNeighbourCannotPresentACloudflareHop(): void
    {
        Request::setTrustedProxies(
            ['127.0.0.1', '172.30.10.2', '104.16.0.0/13'],
            Request::HEADER_X_FORWARDED_FOR,
        );
        $direct = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '172.18.0.9']);
        $direct->headers->set('X-Forwarded-For', '203.0.113.10, 104.16.1.1');
        $this->assertFalse(ClientAddress::cameThroughTrustedCloudflare($direct));

        $viaWorkerPool = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $viaWorkerPool->headers->set('X-Forwarded-For', '203.0.113.10, 104.16.1.1, 172.18.0.9');
        $this->assertFalse(ClientAddress::cameThroughTrustedCloudflare($viaWorkerPool));
    }

    public function testSubscriberAlignsGetClientIpWithTheResolver(): void
    {
        $this->trustCloudflareProxy();
        $request = $this->forwarded('104.16.1.1');
        $request->headers->set('CF-Connecting-IP', '203.0.113.10');

        $kernel = $this->createStub(HttpKernelInterface::class);
        (new ClientAddressSubscriber())->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertSame('203.0.113.10', $request->getClientIp());
        $this->assertSame($request->getClientIp(), ClientAddress::resolve($request));
    }

    public function testAlignKeepsTheCloudflareHopForCodeThatWalksTheChain(): void
    {
        $this->trustLikeProduction();
        $request = $this->productionRequest('203.0.113.7,172.71.172.224,172.71.172.224,172.30.10.2', '203.0.113.7');

        ClientAddress::align($request);

        $this->assertSame('203.0.113.7, 172.71.172.224', $request->headers->get('X-Forwarded-For'));
        $peer = $this->firstPublicHop($request);
        $this->assertNotNull($peer);
        $this->assertTrue(IpUtils::checkIp($peer, self::CLOUDFLARE_RANGE), 'The first public hop must be the Cloudflare edge, not the visitor');
        $this->assertSame('203.0.113.7', $request->getClientIp());
        $this->assertSame('203.0.113.7', ClientAddress::resolve($request));
        $this->assertTrue(ClientAddress::cameThroughTrustedCloudflare($request));
    }

    public function testAlignIsIdempotent(): void
    {
        $this->trustLikeProduction();
        $request = $this->productionRequest('203.0.113.7,172.71.172.224,172.30.10.2', '203.0.113.7');

        ClientAddress::align($request);
        $once = $request->headers->get('X-Forwarded-For');
        ClientAddress::align($request);

        $this->assertSame('203.0.113.7, 172.71.172.224', $once);
        $this->assertSame($once, $request->headers->get('X-Forwarded-For'));
        $this->assertSame('203.0.113.7', $request->getClientIp());

        $fresh = $this->productionRequest((string) $once, '203.0.113.7');
        ClientAddress::align($fresh);
        $this->assertSame($once, $fresh->headers->get('X-Forwarded-For'));
    }

    public function testAlignDropsWhatTheVisitorPutInFrontOfTheChain(): void
    {
        $this->trustLikeProduction();
        $request = $this->productionRequest('172.64.0.1, 198.51.100.50, 203.0.113.7, 172.71.172.224, 172.30.10.2', '203.0.113.7');

        ClientAddress::align($request);

        $this->assertSame('203.0.113.7, 172.71.172.224', $request->headers->get('X-Forwarded-For'));
        $this->assertSame('203.0.113.7', $request->getClientIp());
    }

    public function testAlignLeavesTheHeaderToTheVisitorWhenCloudflareIsTheConnection(): void
    {
        Request::setTrustedProxies([self::CLOUDFLARE_RANGE], Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '172.71.172.224']);
        $request->headers->set('X-Forwarded-For', '198.51.100.50, 203.0.113.7');
        $request->headers->set('CF-Connecting-IP', '203.0.113.7');

        ClientAddress::align($request);

        $this->assertSame('203.0.113.7', $request->headers->get('X-Forwarded-For'));
        $this->assertSame('172.71.172.224', $this->firstPublicHop($request));
        $this->assertSame('203.0.113.7', $request->getClientIp());
    }

    /**
     * @param list<string> $trusted
     */
    #[DataProvider('chainsThatGainNoTrust')]
    public function testAlignLeavesAChainWithoutATrustedCloudflareVisitorUntouched(
        array $trusted,
        string $remote,
        string $forwardedFor,
        string $connectingIp,
        string $expectedClientIp,
    ): void {
        Request::setTrustedProxies($trusted, Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => $remote]);
        $request->headers->set('X-Forwarded-For', $forwardedFor);
        $request->headers->set('CF-Connecting-IP', $connectingIp);

        ClientAddress::align($request);

        $this->assertSame($forwardedFor, $request->headers->get('X-Forwarded-For'));
        $this->assertSame($expectedClientIp, $request->getClientIp());
        $this->assertSame($expectedClientIp, ClientAddress::resolve($request));
    }

    /**
     * @return iterable<string, array{list<string>, string, string, string, string}>
     */
    public static function chainsThatGainNoTrust(): iterable
    {
        $production = ['127.0.0.1', '172.30.10.2', self::CLOUDFLARE_RANGE];
        $chain = '203.0.113.7, 172.71.172.224, 172.30.10.2';

        yield 'Cloudflare range not trusted by the deployment' => [
            ['127.0.0.1', '172.30.10.2'], '127.0.0.1', $chain, '198.51.100.99', '172.71.172.224',
        ];
        yield 'untrusted connection' => [
            $production, '198.51.100.9', $chain, '198.51.100.99', '198.51.100.9',
        ];
        yield 'stranger between Cloudflare and our proxy' => [
            $production, '127.0.0.1', '203.0.113.7, 172.71.172.224, 198.51.100.9, 172.30.10.2', '198.51.100.99', '198.51.100.9',
        ];
        yield 'no Cloudflare hop at all' => [
            $production, '127.0.0.1', '203.0.113.7, 172.30.10.2', '198.51.100.99', '203.0.113.7',
        ];
        yield 'connecting header is a list' => [
            $production, '127.0.0.1', $chain, '198.51.100.99, 198.51.100.98', '203.0.113.7',
        ];
        yield 'connecting header is not an address' => [
            $production, '127.0.0.1', $chain, 'unknown', '203.0.113.7',
        ];
        yield 'connecting header is empty' => [
            $production, '127.0.0.1', $chain, '', '203.0.113.7',
        ];
    }

    private function trustLikeProduction(): void
    {
        Request::setTrustedProxies(['127.0.0.1', '172.30.10.2', self::CLOUDFLARE_RANGE], Request::HEADER_X_FORWARDED_FOR);
    }

    private function productionRequest(string $forwardedFor, string $connectingIp): Request
    {
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $request->headers->set('X-Forwarded-For', $forwardedFor);
        $request->headers->set('CF-Connecting-IP', $connectingIp);

        return $request;
    }

    /**
     * How a consumer outside this class finds the peer: from the connection
     * toward the client, past private and loopback hops.
     */
    private function firstPublicHop(Request $request): ?string
    {
        $chain = array_map('trim', explode(',', (string) $request->headers->get('X-Forwarded-For')));
        $chain[] = (string) $request->server->get('REMOTE_ADDR');

        foreach (array_reverse($chain) as $hop) {
            if (!IpUtils::isPrivateIp($hop)) {
                return $hop;
            }
        }

        return null;
    }

    private function trustProxy(): void
    {
        Request::setTrustedProxies(['10.0.0.8'], Request::HEADER_X_FORWARDED_FOR);
    }

    private function trustCloudflareProxy(): void
    {
        Request::setTrustedProxies(['10.0.0.8', '104.16.0.0/13', '2606:4700::/32'], Request::HEADER_X_FORWARDED_FOR);
    }

    private function forwarded(string $client): Request
    {
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '10.0.0.8']);
        $request->headers->set('X-Forwarded-For', $client);

        return $request;
    }

    private function guard(int $perIp, int $global): SignupGuard
    {
        $config = $this->createStub(ConfigRepository::class);
        $alert = $this->createStub(SignupAnomalyAlert::class);
        $ipFactory = new RateLimiterFactory(['id' => 'signup_ip', 'policy' => 'sliding_window', 'limit' => $perIp, 'interval' => '1 hour'], new InMemoryStorage());
        $globalFactory = new RateLimiterFactory(['id' => 'signup_global', 'policy' => 'sliding_window', 'limit' => $global, 'interval' => '10 minutes'], new InMemoryStorage());

        return new SignupGuard($ipFactory, $globalFactory, new SignupPauseSwitch($config), $alert, new NullLogger());
    }
}
