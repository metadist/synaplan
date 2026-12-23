<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\JwtValidator;
use App\Service\Auth\OidcSessionAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Tests\Support\OidcAccessPolicyFixture;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class OidcTokenServiceTest extends TestCase
{
    private function createService(?HttpClientInterface $httpClient = null): OidcTokenService
    {
        return new OidcTokenService(
            $httpClient ?? $this->createMock(HttpClientInterface::class),
            new OidcSessionAccounts(
                $this->createMock(UserRepository::class),
                $this->createMock(Connection::class),
                $this->createStub(ExternalIdentityRepository::class),
                new NullLogger(),
            ),
            $this->createMock(LoggerInterface::class),
            $this->createMock(JwtValidator::class),
            new AuthCookieFactory('test', 'https://synaplan.example.com'),
            OidcAccessPolicyFixture::open(),
            $providers = OidcProvidersFixture::main('https://keycloak.example.com/realms/test', 'test-client-id', 'test-client-secret'),
            new OidcDiscovery($httpClient ?? $this->createMock(HttpClientInterface::class), new NullLogger(), $providers),
        );
    }

    /**
     * Builds a service wired with mocked discovery + JWT validator so the
     * audience-resolution branches in validateOidcToken / validateBearerToken
     * can be exercised in isolation. Returns the JwtValidator mock so the
     * caller can assert which expectedAudience value was passed through.
     */
    private function createServiceForAudienceTest(
        string $oidcClientId,
        string $oidcBearerAudience,
        ?LoggerInterface $logger = null,
    ): array {
        $discoveryResponse = $this->createMock(ResponseInterface::class);
        $discoveryResponse->method('toArray')->willReturn([
            'issuer' => 'https://keycloak.example.com/realms/test',
            'jwks_uri' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/certs',
        ]);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willReturn($discoveryResponse);

        $jwtValidator = $this->createMock(JwtValidator::class);

        $service = new OidcTokenService(
            $httpClient,
            new OidcSessionAccounts(
                $this->createMock(UserRepository::class),
                $this->createMock(Connection::class),
                $this->createStub(ExternalIdentityRepository::class),
                new NullLogger(),
            ),
            $logger ?? $this->createMock(LoggerInterface::class),
            $jwtValidator,
            new AuthCookieFactory('test', 'https://synaplan.example.com'),
            OidcAccessPolicyFixture::open(),
            $providers = OidcProvidersFixture::main('https://keycloak.example.com/realms/test', $oidcClientId, 'test-client-secret', $oidcBearerAudience),
            new OidcDiscovery($httpClient, new NullLogger(), $providers),
        );

        return [$service, $jwtValidator];
    }

    public function testValidateBearerTokenUsesClientIdAsAudienceWhenBearerAudienceUnset(): void
    {
        [$service, $jwtValidator] = $this->createServiceForAudienceTest(
            oidcClientId: 'synaplan-app',
            oidcBearerAudience: '',
        );

        $jwtValidator->expects($this->once())
            ->method('validateToken')
            ->with(
                'jwt',
                $this->anything(),
                $this->anything(),
                'synaplan-app',
            )
            ->willReturn(['sub' => 'user-1']);

        $this->assertSame(['sub' => 'user-1'], $service->validateBearerToken('jwt'));
    }

    public function testValidateBearerTokenPrefersExplicitBearerAudience(): void
    {
        [$service, $jwtValidator] = $this->createServiceForAudienceTest(
            oidcClientId: 'synaplan-app',
            oidcBearerAudience: 'override-audience',
        );

        $jwtValidator->expects($this->once())
            ->method('validateToken')
            ->with(
                'jwt',
                $this->anything(),
                $this->anything(),
                'override-audience',
            )
            ->willReturn(['sub' => 'user-1']);

        $this->assertSame(['sub' => 'user-1'], $service->validateBearerToken('jwt'));
    }

    public function testValidateBearerTokenFailsClosedWhenNoAudienceConfigured(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('no audience configured'));

        [$service, $jwtValidator] = $this->createServiceForAudienceTest(
            oidcClientId: '',
            oidcBearerAudience: '',
            logger: $logger,
        );

        $jwtValidator->expects($this->never())->method('validateToken');

        $this->assertNull($service->validateBearerToken('jwt'));
    }

    public function testValidateOidcTokenUsesClientIdAsAudienceWhenBearerAudienceUnset(): void
    {
        [$service, $jwtValidator] = $this->createServiceForAudienceTest(
            oidcClientId: 'synaplan-app',
            oidcBearerAudience: '',
        );

        $jwtValidator->expects($this->once())
            ->method('validateToken')
            ->with(
                'jwt',
                $this->anything(),
                $this->anything(),
                'synaplan-app',
            )
            ->willReturn(['sub' => 'user-1', 'email' => 'u@example.com']);

        $userInfo = $service->validateOidcToken('jwt');

        $this->assertNotNull($userInfo);
        $this->assertSame('user-1', $userInfo['sub']);
    }

    public function testValidateOidcTokenPrefersExplicitBearerAudience(): void
    {
        [$service, $jwtValidator] = $this->createServiceForAudienceTest(
            oidcClientId: 'synaplan-app',
            oidcBearerAudience: 'override-audience',
        );

        $jwtValidator->expects($this->once())
            ->method('validateToken')
            ->with(
                'jwt',
                $this->anything(),
                $this->anything(),
                'override-audience',
            )
            ->willReturn(['sub' => 'user-1']);

        $this->assertNotNull($service->validateOidcToken('jwt'));
    }

    public function testValidateOidcTokenToleratesMissingAudienceConfig(): void
    {
        // Cookie path keeps its prior lenient behavior — when nothing is
        // configured, validateOidcToken still calls JwtValidator with
        // expectedAudience=null (which the validator treats as "skip").
        // Bearer path is the strict one (see test above).
        [$service, $jwtValidator] = $this->createServiceForAudienceTest(
            oidcClientId: '',
            oidcBearerAudience: '',
        );

        $jwtValidator->expects($this->once())
            ->method('validateToken')
            ->with(
                'jwt',
                $this->anything(),
                $this->anything(),
                null,
            )
            ->willReturn(['sub' => 'user-1']);

        $this->assertNotNull($service->validateOidcToken('jwt'));
    }

    public function testRevokeOidcTokensSucceeds(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // Mock discovery config
        $discoveryResponse = $this->createMock(ResponseInterface::class);
        $discoveryResponse->method('toArray')->willReturn([
            'issuer' => 'https://keycloak.example.com/realms/test',
            'revocation_endpoint' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/revoke',
            'jwks_uri' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/certs',
        ]);

        // Mock revocation requests
        $revokeResponse = $this->createMock(ResponseInterface::class);
        $revokeResponse->method('getStatusCode')->willReturn(200);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->exactly(3))
            ->method('request')
            ->willReturnCallback(function ($method, $url) use ($discoveryResponse, $revokeResponse) {
                if (str_contains($url, '.well-known')) {
                    return $discoveryResponse;
                }

                return $revokeResponse;
            });

        $service = new OidcTokenService(
            $httpClient,
            new OidcSessionAccounts(
                $this->createMock(UserRepository::class),
                $this->createMock(Connection::class),
                $this->createStub(ExternalIdentityRepository::class),
                new NullLogger(),
            ),
            $logger,
            $this->createMock(JwtValidator::class),
            new AuthCookieFactory('test', 'https://synaplan.example.com'),
            OidcAccessPolicyFixture::open(),
            $providers = OidcProvidersFixture::main('https://keycloak.example.com/realms/test', 'test-client-id', 'test-client-secret'),
            new OidcDiscovery($httpClient, new NullLogger(), $providers),
        );

        $result = $service->revokeOidcTokens('access-token', 'refresh-token', 'keycloak');

        $this->assertTrue($result);
    }

    public function testRevokeOidcTokensReturnsTrueWhenRevocationNotSupported(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // Mock discovery config without revocation_endpoint
        $discoveryResponse = $this->createMock(ResponseInterface::class);
        $discoveryResponse->method('toArray')->willReturn([
            'issuer' => 'https://keycloak.example.com/realms/test',
            'jwks_uri' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/certs',
            // No revocation_endpoint
        ]);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willReturn($discoveryResponse);

        $service = new OidcTokenService(
            $httpClient,
            new OidcSessionAccounts(
                $this->createMock(UserRepository::class),
                $this->createMock(Connection::class),
                $this->createStub(ExternalIdentityRepository::class),
                new NullLogger(),
            ),
            $logger,
            $this->createMock(JwtValidator::class),
            new AuthCookieFactory('test', 'https://synaplan.example.com'),
            OidcAccessPolicyFixture::open(),
            $providers = OidcProvidersFixture::main('https://keycloak.example.com/realms/test', 'test-client-id', 'test-client-secret'),
            new OidcDiscovery($httpClient, new NullLogger(), $providers),
        );

        // Should return true (not an error, just unsupported)
        $result = $service->revokeOidcTokens('access-token', 'refresh-token', 'keycloak');

        $this->assertTrue($result);
    }

    public function testStoreOidcTokensClearsRefreshCookieWhenNull(): void
    {
        $service = $this->createService();

        $response = new \Symfony\Component\HttpFoundation\Response();
        $service->storeOidcTokens($response, 'access-token', null, 300, 'keycloak');

        $cookies = $response->headers->getCookies();
        $refreshCookie = null;
        foreach ($cookies as $cookie) {
            if (OidcTokenService::OIDC_REFRESH_COOKIE === $cookie->getName()) {
                $refreshCookie = $cookie;
            }
        }

        // Refresh cookie should be set as expired (clearing any stale cookie)
        $this->assertNotNull($refreshCookie);
        $this->assertTrue($refreshCookie->isCleared());
    }

    public function testANewSignInWithoutAnIdTokenClearsTheOneOfTheSessionBefore(): void
    {
        $service = $this->createService();

        $response = new \Symfony\Component\HttpFoundation\Response();
        $service->storeOidcTokens($response, 'access-token', null, 300, 'partner/beta', null, newSession: true);

        $idCookie = $this->cookie($response, OidcTokenService::OIDC_ID_TOKEN_COOKIE);
        $this->assertNotNull($idCookie, 'the earlier provider\'s ID token must not reach this one\'s logout');
        $this->assertTrue($idCookie->isCleared());
    }

    public function testARefreshWithoutAnIdTokenKeepsTheSessionsOne(): void
    {
        $service = $this->createService();

        $response = new \Symfony\Component\HttpFoundation\Response();
        $service->storeOidcTokens($response, 'access-token', 'refresh-token', 300, 'keycloak');

        $this->assertNull($this->cookie($response, OidcTokenService::OIDC_ID_TOKEN_COOKIE));
    }

    private function cookie(\Symfony\Component\HttpFoundation\Response $response, string $name): ?\Symfony\Component\HttpFoundation\Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($name === $cookie->getName()) {
                return $cookie;
            }
        }

        return null;
    }

    public function testStoreOidcTokensSetsRefreshCookieWhenProvided(): void
    {
        $service = $this->createService();

        $response = new \Symfony\Component\HttpFoundation\Response();
        $service->storeOidcTokens($response, 'access-token', 'refresh-token', 300, 'keycloak');

        $cookieNames = array_map(fn ($c) => $c->getName(), $response->headers->getCookies());

        $this->assertContains(OidcTokenService::OIDC_REFRESH_COOKIE, $cookieNames);
    }

    public function testRevokeOidcTokensSkipsRefreshRevocationWhenNull(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $discoveryResponse = $this->createMock(ResponseInterface::class);
        $discoveryResponse->method('toArray')->willReturn([
            'issuer' => 'https://keycloak.example.com/realms/test',
            'revocation_endpoint' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/revoke',
            'jwks_uri' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/certs',
        ]);

        $revokeResponse = $this->createMock(ResponseInterface::class);
        $revokeResponse->method('getStatusCode')->willReturn(200);

        $httpClient = $this->createMock(HttpClientInterface::class);
        // 1 discovery + 1 access token revocation (no refresh token revocation)
        $httpClient->expects($this->exactly(2))
            ->method('request')
            ->willReturnCallback(function ($method, $url) use ($discoveryResponse, $revokeResponse) {
                if (str_contains($url, '.well-known')) {
                    return $discoveryResponse;
                }

                return $revokeResponse;
            });

        $service = new OidcTokenService(
            $httpClient,
            new OidcSessionAccounts(
                $this->createMock(UserRepository::class),
                $this->createMock(Connection::class),
                $this->createStub(ExternalIdentityRepository::class),
                new NullLogger(),
            ),
            $logger,
            $this->createMock(JwtValidator::class),
            new AuthCookieFactory('test', 'https://synaplan.example.com'),
            OidcAccessPolicyFixture::open(),
            $providers = OidcProvidersFixture::main('https://keycloak.example.com/realms/test', 'test-client-id', 'test-client-secret'),
            new OidcDiscovery($httpClient, new NullLogger(), $providers),
        );

        $result = $service->revokeOidcTokens('access-token', null, 'keycloak');

        $this->assertTrue($result);
    }

    public function testRefreshOidcTokensReturnsFreshIdToken(): void
    {
        $discoveryResponse = $this->createMock(ResponseInterface::class);
        $discoveryResponse->method('toArray')->willReturn([
            'issuer' => 'https://keycloak.example.com/realms/test',
            'token_endpoint' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/token',
            'jwks_uri' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/certs',
        ]);

        $tokenResponse = $this->createMock(ResponseInterface::class);
        $tokenResponse->method('getStatusCode')->willReturn(200);
        $tokenResponse->method('toArray')->willReturn([
            'access_token' => 'new-access',
            'refresh_token' => 'new-refresh',
            'expires_in' => 300,
            'id_token' => 'fresh-id-token',
        ]);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willReturnCallback(
            function ($method, $url) use ($discoveryResponse, $tokenResponse) {
                return str_contains($url, '.well-known') ? $discoveryResponse : $tokenResponse;
            }
        );

        $service = $this->createService($httpClient);
        $result = $service->refreshOidcTokens('old-refresh', 'keycloak');

        $this->assertNotNull($result);
        $this->assertSame('new-access', $result['access_token']);
        $this->assertSame('fresh-id-token', $result['id_token']);
    }

    public function testRefreshOidcTokensReturnsNullIdTokenWhenProviderOmitsIt(): void
    {
        $discoveryResponse = $this->createMock(ResponseInterface::class);
        $discoveryResponse->method('toArray')->willReturn([
            'issuer' => 'https://keycloak.example.com/realms/test',
            'token_endpoint' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/token',
            'jwks_uri' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/certs',
        ]);

        $tokenResponse = $this->createMock(ResponseInterface::class);
        $tokenResponse->method('getStatusCode')->willReturn(200);
        $tokenResponse->method('toArray')->willReturn([
            'access_token' => 'new-access',
            'refresh_token' => 'new-refresh',
            'expires_in' => 300,
            // no id_token
        ]);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willReturnCallback(
            function ($method, $url) use ($discoveryResponse, $tokenResponse) {
                return str_contains($url, '.well-known') ? $discoveryResponse : $tokenResponse;
            }
        );

        $service = $this->createService($httpClient);
        $result = $service->refreshOidcTokens('old-refresh', 'keycloak');

        $this->assertNotNull($result);
        $this->assertArrayHasKey('id_token', $result);
        $this->assertNull($result['id_token']);
    }

    public function testGetEndSessionUrlReturnsUrlWhenSupported(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // Mock discovery config
        $discoveryResponse = $this->createMock(ResponseInterface::class);
        $discoveryResponse->method('toArray')->willReturn([
            'issuer' => 'https://keycloak.example.com/realms/test',
            'end_session_endpoint' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/logout',
            'jwks_uri' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/certs',
        ]);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willReturn($discoveryResponse);

        $service = new OidcTokenService(
            $httpClient,
            new OidcSessionAccounts(
                $this->createMock(UserRepository::class),
                $this->createMock(Connection::class),
                $this->createStub(ExternalIdentityRepository::class),
                new NullLogger(),
            ),
            $logger,
            $this->createMock(JwtValidator::class),
            new AuthCookieFactory('test', 'https://synaplan.example.com'),
            OidcAccessPolicyFixture::open(),
            $providers = OidcProvidersFixture::main('https://keycloak.example.com/realms/test', 'test-client-id', 'test-client-secret'),
            new OidcDiscovery($httpClient, new NullLogger(), $providers),
        );

        $logoutUrl = $service->getEndSessionUrl('https://app.example.com', 'keycloak');

        $this->assertIsString($logoutUrl);
        $this->assertStringContainsString('logout', $logoutUrl);
        $this->assertStringContainsString('post_logout_redirect_uri=', $logoutUrl);
        $this->assertStringContainsString('client_id=test-client-id', $logoutUrl);
    }

    public function testGetEndSessionUrlReturnsNullWhenNotSupported(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // Mock discovery config without end_session_endpoint
        $discoveryResponse = $this->createMock(ResponseInterface::class);
        $discoveryResponse->method('toArray')->willReturn([
            'issuer' => 'https://keycloak.example.com/realms/test',
            'jwks_uri' => 'https://keycloak.example.com/realms/test/protocol/openid-connect/certs',
            // No end_session_endpoint
        ]);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willReturn($discoveryResponse);

        $service = new OidcTokenService(
            $httpClient,
            new OidcSessionAccounts(
                $this->createMock(UserRepository::class),
                $this->createMock(Connection::class),
                $this->createStub(ExternalIdentityRepository::class),
                new NullLogger(),
            ),
            $logger,
            $this->createMock(JwtValidator::class),
            new AuthCookieFactory('test', 'https://synaplan.example.com'),
            OidcAccessPolicyFixture::open(),
            $providers = OidcProvidersFixture::main('https://keycloak.example.com/realms/test', 'test-client-id', 'test-client-secret'),
            new OidcDiscovery($httpClient, new NullLogger(), $providers),
        );

        $logoutUrl = $service->getEndSessionUrl('https://app.example.com', 'keycloak');

        $this->assertNull($logoutUrl);
    }
}
