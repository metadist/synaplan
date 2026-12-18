<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\JwtValidator;
use App\Service\Auth\OidcSessionAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProvider;
use App\Tests\Support\OidcAccessPolicyFixture;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\DBAL\Connection;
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

    /** @var list<array{method: string, url: string, body: array<string, string>}> */
    private array $sent = [];

    /** @var list<array{jwksUri: string, expectedIssuer: string, expectedAudience: string|null}> */
    private array $validated = [];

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

    private function service(): OidcTokenService
    {
        $this->sent = [];
        $this->validated = [];

        $http = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = [];
            parse_str(is_string($options['body'] ?? null) ? $options['body'] : '', $body);
            $this->sent[] = ['method' => $method, 'url' => $url, 'body' => array_map('strval', $body)];

            foreach ([self::MAIN, self::ACME] as $issuer) {
                if ($url === $issuer.'/.well-known/openid-configuration') {
                    return new MockResponse((string) json_encode([
                        'issuer' => $issuer,
                        'token_endpoint' => $issuer.'/token',
                        'jwks_uri' => $issuer.'/certs',
                        'end_session_endpoint' => $issuer.'/logout',
                        'revocation_endpoint' => $issuer.'/revoke',
                    ]));
                }
            }

            return new MockResponse((string) json_encode(['access_token' => 'new', 'expires_in' => 300]));
        });

        $validator = $this->createStub(JwtValidator::class);
        $validator->method('validateToken')->willReturnCallback(function (string $token, string $jwksUri, string $expectedIssuer, ?string $expectedAudience = null): ?array {
            $this->validated[] = ['jwksUri' => $jwksUri, 'expectedIssuer' => $expectedIssuer, 'expectedAudience' => $expectedAudience];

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
            new OidcDiscovery($http, new NullLogger(), $providers),
        );
    }
}
