<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\JwtValidator;
use App\Service\Auth\OidcProviderUnavailableException;
use App\Service\Auth\OidcSessionAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Security\HostResolver;
use App\Service\Security\SsrfGuard;
use App\Tests\Support\OidcAccessPolicyFixture;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Each token call works with the provider its key names: its discovery
 * document, its client and its audience, and never another provider's.
 * The partner here is registered by the test only.
 */
final class OidcProviderTokensTest extends TestCase
{
    private const MAIN = 'https://login.example.test/realms/synaplan';
    private const ACME = 'https://login.acme.example/realms/main';

    /** @var list<array{method: string, url: string, body: array<string, string>, maxRedirects: int|null}> */
    private array $sent = [];

    /** @var list<array{jwksUri: string, expectedIssuer: string, expectedAudience: string|null}> */
    private array $validated = [];

    /** @var list<bool> whether each validation required the token to carry an expiry */
    private array $expiryRequired = [];

    /** @var list<array<string, mixed>> the HTTP options of each key download */
    private array $keyOptions = [];

    /** A public host for a partner's token address on another host than its issuer. */
    private const CDN = 'tokens.acme-cdn.example';

    /** @var array<string, list<string>> what DNS answers for each host name */
    private array $dns = [];

    public function testARefreshGoesToTheProviderTheKeyNames(): void
    {
        $service = $this->service();

        $service->refreshOidcTokens('main-refresh', 'keycloak');
        $service->refreshOidcTokens('acme-refresh', 'partner/acme');

        $posts = array_values(array_filter($this->sent, static fn (array $sent): bool => 'POST' === $sent['method']));
        self::assertCount(2, $posts);
        self::assertSame(self::MAIN.'/token', $posts[0]['url']);
        self::assertSame('test-client-id', $posts[0]['body']['client_id']);
        self::assertSame('test-client-secret', $posts[0]['body']['client_secret']);
        self::assertSame(self::ACME.'/token', $posts[1]['url']);
        self::assertSame('synaplan', $posts[1]['body']['client_id']);
        self::assertSame('test-acme-secret', $posts[1]['body']['client_secret']);
        self::assertNull($posts[0]['maxRedirects'], 'The main provider\'s refresh sets no option and follows redirects as before.');
        self::assertSame(0, $posts[1]['maxRedirects'], 'A partner\'s refresh follows none.');
    }

    public function testATokenIsValidatedAgainstItsOwnProvider(): void
    {
        $service = $this->service();

        $service->validateOidcToken('a.b.c', 'keycloak');
        $service->validateOidcToken('a.b.c', 'partner/acme');

        self::assertSame([
            ['jwksUri' => self::MAIN.'/certs', 'expectedIssuer' => self::MAIN, 'expectedAudience' => 'test-client-id'],
            ['jwksUri' => self::ACME.'/certs', 'expectedIssuer' => self::ACME, 'expectedAudience' => 'synaplan'],
        ], $this->validated);
    }

    public function testOnlyAPartnersTokenMustCarryAnExpiryAtSignInAndOnEveryRequest(): void
    {
        $service = $this->service();

        $service->validateOidcToken('a.b.c', 'keycloak');
        $service->validateOidcToken('a.b.c', 'partner/acme');
        $service->resolveLoginClaims('a.b.c', 'keycloak');
        $service->resolveLoginClaims('a.b.c', 'partner/acme');

        self::assertSame([false, true, false, true], $this->expiryRequired);
    }

    public function testAPartnersKeysAreReadWithoutRedirectsAndTheMainProvidersAsBefore(): void
    {
        $service = $this->service();

        $service->validateOidcToken('a.b.c', 'keycloak');
        $service->validateOidcToken('a.b.c', 'partner/acme');

        self::assertSame([[], ['max_redirects' => 0]], $this->keyOptions);
    }

    public function testKeysThatCannotBeReadMakeNoSessionTokenValidButPostponeARefreshedOne(): void
    {
        $service = $this->service(keysDown: true);

        self::assertNull($service->validateOidcToken('a.b.c', 'partner/acme'), 'A request falls back to the app token, as before.');
        self::assertNull($service->getUserFromOidcToken('a.b.c', 'partner/acme'));

        $this->expectException(OidcProviderUnavailableException::class);
        $service->getUserFromRefreshedToken('a.b.c', 'partner/acme');
    }

    public function testARefreshedTokenOfAProviderThatIsOffNamesNoAccount(): void
    {
        self::assertNull($this->service(keysDown: true)->getUserFromRefreshedToken('a.b.c', 'partner/beta'));
        self::assertSame([], $this->validated);
    }

    public function testAPartnerSignInNeedsAJwtAccessToken(): void
    {
        $service = $this->service();

        self::assertNull($service->resolveLoginClaims('opaque-access-token', 'partner/acme'));

        self::assertSame([], $this->sent, 'No userinfo call: an opaque token would lose the session at the first refresh.');
        self::assertSame([], $this->validated);
    }

    public function testAnUnknownKeyOrAPartnerThatIsOffReachesNoProvider(): void
    {
        $service = $this->service();

        foreach (['partner/unknown', 'partner/beta', 'google'] as $key) {
            self::assertNull($service->refreshOidcTokens('refresh', $key));
            self::assertNull($service->validateOidcToken('a.b.c', $key));
            self::assertNull($service->getEndSessionUrl('https://app.example.test', $key));
            self::assertFalse($service->revokeOidcTokens('access', 'refresh', $key));
        }

        self::assertSame([], $this->sent);
        self::assertSame([], $this->validated);
    }

    #[DataProvider('refusals')]
    public function testAStatusThatRefusesTheRefreshTokenEndsTheSession(int $status): void
    {
        self::assertNull($this->service(tokenStatus: $status)->refreshAtProvider('acme-refresh', 'partner/acme'));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function refusals(): iterable
    {
        yield 'invalid_grant' => [400];
        yield 'invalid_client' => [401];
        yield 'forbidden' => [403];
    }

    #[DataProvider('noAnswers')]
    public function testAStatusThatSaysNothingAboutTheRefreshTokenIsAnOutage(int $status): void
    {
        $service = $this->service(tokenStatus: $status);

        $this->expectException(OidcProviderUnavailableException::class);
        $service->refreshAtProvider('acme-refresh', 'partner/acme');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function noAnswers(): iterable
    {
        yield 'server error' => [500];
        yield 'bad gateway' => [502];
        yield 'unavailable' => [503];
        yield 'gateway timeout' => [504];
        yield 'request timeout' => [408];
        yield 'too many requests' => [429];
    }

    public function testARequestThatDoesNotGetThroughIsAnOutage(): void
    {
        $service = $this->service(tokenUnreachable: true);

        $this->expectException(OidcProviderUnavailableException::class);
        $service->refreshAtProvider('acme-refresh', 'partner/acme');
    }

    public function testADiscoveryDocumentThatCannotBeReadIsAnOutage(): void
    {
        $service = $this->service(discoveryDown: [self::ACME]);

        try {
            $service->refreshAtProvider('acme-refresh', 'partner/acme');
            self::fail('An unreadable discovery document is no refusal.');
        } catch (OidcProviderUnavailableException) {
        }
        self::assertSame([], $this->posts(), 'The refresh token is sent nowhere.');
    }

    /**
     * A partner is checked against the main provider's issuer, so it cannot
     * refresh while the main provider's document is unreadable. Its
     * sessions wait; they do not end.
     */
    public function testAPartnerWaitsWhileTheMainProvidersDocumentCannotBeRead(): void
    {
        $service = $this->service(discoveryDown: [self::MAIN]);

        try {
            $service->refreshAtProvider('acme-refresh', 'partner/acme');
            self::fail('The partner did not refuse anything.');
        } catch (OidcProviderUnavailableException) {
        }
        self::assertSame([], $this->posts());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function refusedDocuments(): iterable
    {
        yield 'another issuer' => [['issuer' => 'https://login.other.example/realms/main']];
        yield 'a token address inside the network' => [['token_endpoint' => 'https://tokens.internal.example/token']];
    }

    /**
     * A partner its discovery refuses has not gone quiet: waiting would keep
     * its sessions alive on a configuration nobody may use.
     *
     * @param array<string, string> $document
     */
    #[DataProvider('refusedDocuments')]
    public function testADiscoveryThatRefusesThePartnerEndsTheSession(array $document): void
    {
        $service = $this->service(acmeDocument: $document);

        self::assertNull($service->refreshAtProvider('acme-refresh', 'partner/acme'));
        self::assertSame([], $this->posts(), 'The refresh token is sent nowhere.');
    }

    public function testATokenAddressThatNowReachesTheNetworkEndsTheSession(): void
    {
        $service = $this->service(acmeDocument: ['token_endpoint' => 'https://'.self::CDN.'/token']);
        self::assertNotNull($service->refreshAtProvider('acme-refresh', 'partner/acme'));

        $this->dns[self::CDN] = ['10.20.0.7'];

        self::assertNull($service->refreshAtProvider('acme-refresh', 'partner/acme'), 'A private address is refused, not waited for.');
        self::assertCount(1, $this->posts(), 'The second refresh token is sent nowhere.');
    }

    public function testATokenAddressWithoutADnsAnswerIsAnOutage(): void
    {
        $service = $this->service(acmeDocument: ['token_endpoint' => 'https://'.self::CDN.'/token']);
        self::assertNotNull($service->refreshAtProvider('acme-refresh', 'partner/acme'));

        $this->dns[self::CDN] = [];

        try {
            $service->refreshAtProvider('acme-refresh', 'partner/acme');
            self::fail('A name without an answer is no refusal.');
        } catch (OidcProviderUnavailableException) {
        }
        self::assertCount(1, $this->posts());
    }

    /**
     * The document is read anew on a fresh worker. A name without an answer
     * at that moment keeps the session waiting, and the next refresh reads
     * the document again.
     */
    public function testATokenAddressWithoutADnsAnswerWhileTheDocumentIsReadIsAnOutage(): void
    {
        $service = $this->service(acmeDocument: ['token_endpoint' => 'https://'.self::CDN.'/token']);
        $this->dns[self::CDN] = [];

        try {
            $service->refreshAtProvider('acme-refresh', 'partner/acme');
            self::fail('A name without an answer is no refusal.');
        } catch (OidcProviderUnavailableException) {
        }
        self::assertSame([], $this->posts(), 'The refresh token is sent nowhere.');

        $this->dns[self::CDN] = ['93.184.215.14'];

        self::assertNotNull($service->refreshAtProvider('acme-refresh', 'partner/acme'));
        self::assertCount(1, $this->posts());
    }

    public function testAProviderThatIsOffOrUnknownIsARefusalNotAnOutage(): void
    {
        $service = $this->service();

        self::assertNull($service->refreshAtProvider('refresh', 'partner/beta'));
        self::assertNull($service->refreshAtProvider('refresh', 'partner/unknown'));
        self::assertSame([], $this->sent);
    }

    /**
     * Installs with one provider: every failed refresh is still null, as
     * before partners.
     */
    public function testTheMainProvidersRefreshAnswersNullForRefusalAndOutageAlike(): void
    {
        self::assertNull($this->service(tokenStatus: 400)->refreshOidcTokens('main-refresh', 'keycloak'));
        self::assertNull($this->service(tokenStatus: 503)->refreshOidcTokens('main-refresh', 'keycloak'));
        self::assertNull($this->service(tokenUnreachable: true)->refreshOidcTokens('main-refresh', 'keycloak'));
        self::assertNull($this->service(discoveryDown: [self::MAIN])->refreshOidcTokens('main-refresh', 'keycloak'));
    }

    /**
     * @return list<array{method: string, url: string, body: array<string, string>, maxRedirects: int|null}>
     */
    private function posts(): array
    {
        return array_values(array_filter($this->sent, static fn (array $sent): bool => 'POST' === $sent['method']));
    }

    /**
     * @param list<string>          $discoveryDown issuers whose discovery document answers 503
     * @param bool                  $keysDown      the signing keys cannot be read
     * @param array<string, string> $acmeDocument  fields that replace those of the partner's discovery document
     */
    private function service(int $tokenStatus = 200, bool $tokenUnreachable = false, array $discoveryDown = [], bool $keysDown = false, array $acmeDocument = []): OidcTokenService
    {
        $this->sent = [];
        $this->validated = [];
        $this->expiryRequired = [];
        $this->keyOptions = [];
        $this->dns = [self::CDN => ['93.184.215.14'], 'tokens.internal.example' => ['10.20.0.7']];

        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($tokenStatus, $tokenUnreachable, $discoveryDown, $acmeDocument): ResponseInterface {
            $body = [];
            parse_str(is_string($options['body'] ?? null) ? $options['body'] : '', $body);
            $this->sent[] = ['method' => $method, 'url' => $url, 'body' => array_map('strval', $body), 'maxRedirects' => $options['max_redirects'] ?? null];

            foreach ([self::MAIN, self::ACME] as $issuer) {
                if ($url === $issuer.'/.well-known/openid-configuration') {
                    if (in_array($issuer, $discoveryDown, true)) {
                        return new MockResponse('', ['http_code' => 503]);
                    }

                    return new MockResponse((string) json_encode((self::ACME === $issuer ? $acmeDocument : []) + [
                        'issuer' => $issuer,
                        'authorization_endpoint' => $issuer.'/auth',
                        'token_endpoint' => $issuer.'/token',
                        'jwks_uri' => $issuer.'/certs',
                        'end_session_endpoint' => $issuer.'/logout',
                        'revocation_endpoint' => $issuer.'/revoke',
                    ]));
                }
            }

            if ($tokenUnreachable) {
                return new MockResponse('', ['error' => 'Connection refused']);
            }

            return new MockResponse((string) json_encode(['access_token' => 'new', 'expires_in' => 300]), ['http_code' => $tokenStatus]);
        });

        $validator = $this->createStub(JwtValidator::class);
        $validator->method('validateToken')->willReturnCallback(function (string $token, string $jwksUri, string $expectedIssuer, ?string $expectedAudience = null, ?\Closure $requestOptions = null, bool $requireExpiry = false) use ($keysDown): ?array {
            $this->validated[] = ['jwksUri' => $jwksUri, 'expectedIssuer' => $expectedIssuer, 'expectedAudience' => $expectedAudience];
            $this->expiryRequired[] = $requireExpiry;
            $this->keyOptions[] = null === $requestOptions ? [] : $requestOptions();
            if ($keysDown) {
                throw new OidcProviderUnavailableException('The signing keys could not be fetched.');
            }

            return null;
        });

        $providers = OidcProvidersFixture::withPartners(
            self::MAIN,
            OidcProvider::partner('acme', 'ACME', self::ACME, 'synaplan', 'test-acme-secret'),
            OidcProvider::partner('beta', 'Beta', 'https://login.beta.example/realms/main', 'synaplan', 'test-beta-secret', enabled: false),
        );

        return new OidcTokenService(
            $http,
            new OidcSessionAccounts(
                $this->createStub(UserRepository::class),
                $this->createStub(Connection::class),
                $this->createStub(ExternalIdentityRepository::class),
                new NullLogger(),
            ),
            new NullLogger(),
            $validator,
            new AuthCookieFactory('test', 'https://app.example.test'),
            OidcAccessPolicyFixture::open(),
            $providers,
            new OidcDiscovery($http, new NullLogger(), $providers, new SsrfGuard(new class(fn (string $host): array => $this->dns[$host] ?? []) implements HostResolver {
                /**
                 * @param \Closure(string): list<string> $answers
                 */
                public function __construct(private readonly \Closure $answers)
                {
                }

                public function addresses(string $host): array
                {
                    return ($this->answers)($host);
                }
            })),
        );
    }
}
