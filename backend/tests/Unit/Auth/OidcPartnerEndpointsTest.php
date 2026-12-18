<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\AI\Catalog\ProviderCatalog;
use App\Service\Auth\OidcProviderUnavailableException;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use App\Service\Egress\EgressCall;
use App\Service\Egress\EgressConfig;
use App\Service\Egress\EgressHttpClient;
use App\Service\Egress\EgressMetrics;
use App\Service\Egress\EgressMode;
use App\Service\Egress\EgressPolicy;
use App\Service\Egress\EgressTypedUrlGuard;
use App\Service\Security\HostResolver;
use App\Service\Security\SsrfGuard;
use App\Tests\Support\OidcProvidersFixture;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A partner's discovery document names the addresses this install calls
 * (token, keys, userinfo, revocation) and sends browsers to (authorization,
 * sign-out). The partner is trusted with its own issuer's host, not with
 * the browser's script context or the install's network.
 */
final class OidcPartnerEndpointsTest extends TestCase
{
    private const MAIN = 'https://login.example.test/realms/synaplan';
    private const ACME = 'https://login.acme.example/realms/main';

    /** A public host the test resolver answers for. */
    private const PUBLIC_HOST = 'keys.acme-cdn.example';

    public function testEndpointsOnTheIssuersHostAreAccepted(): void
    {
        $document = $this->discovery($this->keycloakLike(self::ACME))->document($this->acme());

        self::assertSame(self::ACME.'/protocol/openid-connect/logout', $document['end_session_endpoint']);
    }

    public function testAnEndpointOnAnotherPublicHttpsHostIsAccepted(): void
    {
        $document = $this->discovery([...$this->keycloakLike(self::ACME), 'jwks_uri' => 'https://'.self::PUBLIC_HOST.'/certs'])->document($this->acme());

        self::assertSame('https://'.self::PUBLIC_HOST.'/certs', $document['jwks_uri']);
    }

    #[DataProvider('refusedAddresses')]
    public function testAPartnerThatNamesAnAddressItMayNotUseIsRefused(string $field, mixed $address): void
    {
        $log = new TestHandler();
        $discovery = $this->discovery([...$this->keycloakLike(self::ACME), $field => $address], $log);

        try {
            $discovery->document($this->acme());
            self::fail($field.' was accepted.');
        } catch (\UnexpectedValueException) {
        }

        self::assertTrue($log->hasErrorThatContains('its discovery document names an address it may not use'));
        $record = $log->getRecords()[0];
        self::assertSame($field, $record->context['field'] ?? null);
        self::assertArrayNotHasKey('url', $record->context, 'The refused address is not logged.');
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function refusedAddresses(): iterable
    {
        yield 'a script as the sign-out address' => ['end_session_endpoint', "javascript:import('https://evil.example/x.js')//"];
        yield 'a data URL as the authorization address' => ['authorization_endpoint', 'data:text/html,<script>alert(1)</script>'];
        yield 'plain http beside an https issuer' => ['token_endpoint', 'http://login.acme.example/realms/main/token'];
        yield 'a relative address' => ['token_endpoint', '/realms/main/token'];
        yield 'the cloud metadata address' => ['userinfo_endpoint', 'https://169.254.169.254/latest/meta-data/'];
        yield 'a private address' => ['jwks_uri', 'https://10.0.0.5/certs'];
        yield 'loopback' => ['revocation_endpoint', 'https://127.0.0.1:8443/revoke'];
        yield 'localhost' => ['token_endpoint', 'https://localhost/token'];
        yield 'a name that resolves into the network' => ['jwks_uri', 'https://qdrant.internal.example/certs'];
        yield 'the issuer\'s internal host on another port' => ['token_endpoint', 'https://login.acme.example:8443/token'];
        yield 'credentials in the address' => ['token_endpoint', 'https://user:pass@login.acme.example/realms/main/token'];
        yield 'not a string' => ['jwks_uri', ['https://login.acme.example/certs']];
        yield 'a local name without a DNS answer' => ['jwks_uri', 'https://keys.localhost/certs'];
        yield 'an ambiguous numeric host' => ['token_endpoint', 'https://2130706433/token'];
        yield 'another scheme on a host without a DNS answer' => ['token_endpoint', 'ftp://gone.acme-cdn.example/token'];
        yield 'credentials on a host without a DNS answer' => ['token_endpoint', 'https://user:pass@gone.acme-cdn.example/token'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredAddresses(): iterable
    {
        yield 'the authorization address' => ['authorization_endpoint'];
        yield 'the token address' => ['token_endpoint'];
        yield 'the signing keys' => ['jwks_uri'];
    }

    #[DataProvider('requiredAddresses')]
    public function testAPartnerWithoutAnAddressItSignsInWithIsRefused(string $field): void
    {
        $document = $this->keycloakLike(self::ACME);
        unset($document[$field]);
        $log = new TestHandler();

        try {
            $this->discovery($document, $log)->document($this->acme());
            self::fail($field.' may not be missing.');
        } catch (\UnexpectedValueException) {
        }

        self::assertSame($field, $log->getRecords()[0]->context['field'] ?? null);
    }

    public function testAnAddressWithoutADnsAnswerWhileTheDocumentIsReadIsAnOutage(): void
    {
        $log = new TestHandler();
        $discovery = $this->discovery([...$this->keycloakLike(self::ACME), 'jwks_uri' => 'https://gone.acme-cdn.example/certs'], $log);

        try {
            $discovery->document($this->acme());
            self::fail('A name without an answer is no refusal.');
        } catch (OidcProviderUnavailableException) {
        }

        self::assertTrue($log->hasWarningThatContains('OIDC partner discovery postponed: an address has no DNS answer'));
        self::assertSame('jwks_uri', $log->getRecords()[0]->context['field'] ?? null);
        self::assertFalse($log->hasErrorRecords(), 'Nothing is refused.');
    }

    public function testAPartnerMayLeaveOutUserinfoRevocationAndSignOut(): void
    {
        $document = $this->keycloakLike(self::ACME);
        unset($document['userinfo_endpoint'], $document['revocation_endpoint'], $document['end_session_endpoint']);

        self::assertArrayNotHasKey('end_session_endpoint', $this->discovery($document)->document($this->acme()));
    }

    public function testARequestToThePartnersOwnHostFollowsNoRedirect(): void
    {
        self::assertSame(['max_redirects' => 0], $this->discovery([])->requestOptions($this->acme(), self::ACME.'/protocol/openid-connect/token'));
    }

    public function testARequestToAnotherHostGoesToTheAddressCheckedNow(): void
    {
        $options = $this->discovery([])->requestOptions($this->acme(), 'https://'.self::PUBLIC_HOST.'/certs');

        self::assertSame(0, $options['max_redirects'] ?? null);
        self::assertSame('93.184.215.14', $options['resolve'][self::PUBLIC_HOST] ?? null, 'A later DNS answer cannot move the request into the network.');
        self::assertTrue(EgressCall::isPinned($options), 'The egress client keeps the pin behind a proxy.');
        self::assertFalse(EgressCall::isTyped($options), 'The egress allowlist still decides the host.');
    }

    public function testBehindAProxyARequestToAnotherHostStillGoesToTheAddressCheckedNow(): void
    {
        $url = 'https://'.self::PUBLIC_HOST.'/certs';
        $connectTo = null;
        $transport = new MockHttpClient(function (string $method, string $requested, array $options) use (&$connectTo): MockResponse {
            $connectTo = $options['extra']['curl'][\CURLOPT_CONNECT_TO] ?? null;

            return new MockResponse('{"keys":[]}');
        });
        $guard = new class implements EgressTypedUrlGuard {
            public function allows(string $url): bool
            {
                return false;
            }

            public function pins(string $host): array
            {
                return [];
            }
        };
        EgressConfig::setModeOverride(EgressMode::Off);
        putenv('EGRESS_PROXY=http://127.0.0.1:9');
        try {
            $config = new EgressConfig();
            $egress = new EgressHttpClient($transport, new EgressPolicy($config, $guard, ProviderCatalog::builtIn()), $config, $guard, new EgressMetrics());
            $egress->request('GET', $url, $this->discovery([])->requestOptions($this->acme(), $url))->getStatusCode();
        } finally {
            putenv('EGRESS_PROXY');
            EgressConfig::setModeOverride(null);
        }

        self::assertSame([self::PUBLIC_HOST.':443:93.184.215.14:443'], $connectTo, 'The proxy is sent to the checked address, not asked to resolve the name.');
    }

    public function testARequestToAnotherHostThatNowResolvesIntoTheNetworkIsRefused(): void
    {
        $log = new TestHandler();

        try {
            $this->discovery([], $log)->requestOptions($this->acme(), 'https://qdrant.internal.example/certs');
            self::fail('The request was allowed.');
        } catch (\UnexpectedValueException) {
        }

        self::assertTrue($log->hasErrorThatContains('no longer reaches a public host'));
    }

    public function testARequestToAnotherHostWithoutADnsAnswerIsAnOutage(): void
    {
        $log = new TestHandler();

        try {
            $this->discovery([], $log)->requestOptions($this->acme(), 'https://gone.acme-cdn.example/certs');
            self::fail('The request was allowed.');
        } catch (OidcProviderUnavailableException) {
        }

        self::assertTrue($log->hasWarningThatContains('its address has no DNS answer'), 'The session waits; nothing is refused.');
    }

    public function testTheMainProvidersRequestsKeepTheirOptions(): void
    {
        $providers = OidcProvidersFixture::main(self::MAIN);
        $main = $providers->main();
        self::assertNotNull($main);

        self::assertSame([], $this->discovery([], providers: $providers)->requestOptions($main, 'http://keycloak:8080/realms/synaplan/protocol/openid-connect/certs'));
    }

    public function testAnHttpIssuerMayNameHttpAddressesOnItsOwnHost(): void
    {
        $issuer = 'http://host.docker.internal:8080/realms/alpha';
        $alpha = OidcProvider::partner('alpha', 'Alpha', $issuer, 'synaplan', 'test-alpha-secret');

        $document = $this->discovery($this->keycloakLike($issuer), issuer: $issuer)->document($alpha);

        self::assertSame($issuer.'/protocol/openid-connect/token', $document['token_endpoint']);
    }

    public function testTheMainProviderIsNotChecked(): void
    {
        $providers = OidcProvidersFixture::main(self::MAIN);
        $main = $providers->main();
        self::assertNotNull($main);

        $document = $this->discovery([...$this->keycloakLike(self::MAIN), 'token_endpoint' => 'http://keycloak:8080/realms/synaplan/token'], issuer: self::MAIN, providers: $providers)->document($main);

        self::assertSame('http://keycloak:8080/realms/synaplan/token', $document['token_endpoint'], 'Installs with one provider read their document as before.');
    }

    public function testAPartnersDocumentIsReadWithoutFollowingRedirects(): void
    {
        $options = [];
        $http = new MockHttpClient(function (string $method, string $url, array $sent) use (&$options): MockResponse {
            $options[] = $sent['max_redirects'] ?? null;

            return new MockResponse((string) json_encode(str_starts_with($url, self::ACME) ? $this->keycloakLike(self::ACME) : $this->keycloakLike(self::MAIN)));
        });
        $providers = OidcProvidersFixture::main(self::MAIN);
        $discovery = new OidcDiscovery($http, new Logger('test'), $providers);

        $discovery->document($this->acme());

        self::assertSame([0, null], $options, 'The partner\'s document: no redirect. The main provider\'s: no option, the client default, as before.');
    }

    /**
     * @return array<string, string>
     */
    private function keycloakLike(string $issuer): array
    {
        $base = $issuer.'/protocol/openid-connect';

        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $base.'/auth',
            'token_endpoint' => $base.'/token',
            'jwks_uri' => $base.'/certs',
            'userinfo_endpoint' => $base.'/userinfo',
            'revocation_endpoint' => $base.'/revoke',
            'end_session_endpoint' => $base.'/logout',
        ];
    }

    /**
     * @param array<string, mixed> $document
     */
    private function discovery(array $document, ?TestHandler $log = null, string $issuer = self::ACME, ?OidcProviders $providers = null): OidcDiscovery
    {
        $http = new MockHttpClient(static fn (string $method, string $url): MockResponse => $url === $issuer.'/.well-known/openid-configuration'
            ? new MockResponse((string) json_encode($document))
            : new MockResponse('', ['http_code' => 503]));
        $resolver = new class(self::PUBLIC_HOST) implements HostResolver {
            public function __construct(private readonly string $publicHost)
            {
            }

            public function addresses(string $host): array
            {
                return match ($host) {
                    $this->publicHost => ['93.184.215.14'],
                    'qdrant.internal.example' => ['10.20.0.7'],
                    // The operator may run the issuer inside the network.
                    'login.acme.example' => ['10.20.0.8'],
                    default => [],
                };
            }
        };

        return new OidcDiscovery($http, new Logger('test', null === $log ? [] : [$log]), $providers ?? OidcProvidersFixture::none(), new SsrfGuard($resolver));
    }

    private function acme(): OidcProvider
    {
        return OidcProvider::partner('acme', 'ACME', self::ACME, 'synaplan', 'test-acme-secret');
    }
}
