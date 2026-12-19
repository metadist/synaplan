<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\PartnerOidcController;
use App\Entity\Token;
use App\Entity\User;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\JwtValidator;
use App\Service\Auth\OidcAccessPolicy;
use App\Service\Auth\OidcProviderUnavailableException;
use App\Service\Auth\OidcSessionAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProviders;
use App\Service\Auth\TokenService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RouterInterface;

/**
 * The partner sign-in routes through the whole kernel: a signed-out browser
 * reaches them (the firewall's PUBLIC_ACCESS rule), and a partner set in
 * `OIDC_PARTNER_ISSUERS` is read, listed and started.
 */
final class PartnerOidcRoutesTest extends WebTestCase
{
    private const VARIABLES = ['OIDC_PARTNER_ISSUERS', 'OIDC_PARTNER_ACME_CLIENT_SECRET'];
    private const ACME = 'https://login.acme.example/realms/main';

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
        parent::tearDown();
    }

    public function testASignedOutBrowserReachesAnUnknownPartnerAndGetsTheRefusal(): void
    {
        $client = static::createClient();

        foreach (['login', 'callback'] as $route) {
            $client->request('GET', '/api/v1/auth/partner/acme/'.$route);

            self::assertResponseStatusCodeSame(302);
            self::assertStringContainsString('error_code='.PartnerOidcController::UNAVAILABLE_CODE, (string) $client->getResponse()->headers->get('Location'));
        }
    }

    public function testAPartnerFromTheEnvironmentIsListedAndItsSignInStarts(): void
    {
        $this->setVariable('OIDC_PARTNER_ISSUERS', (string) json_encode([[
            'slug' => 'acme',
            'name' => 'ACME Cloud',
            'issuer' => self::ACME,
            'clientId' => 'synaplan',
            'listed' => true,
        ]]));
        $this->setVariable('OIDC_PARTNER_ACME_CLIENT_SECRET', 'test-partner-acme-secret');
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        $container->set(OidcDiscovery::class, new OidcDiscovery(new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse((string) json_encode(
            str_starts_with($url, self::ACME)
                ? ['issuer' => self::ACME, 'authorization_endpoint' => self::ACME.'/protocol/openid-connect/auth', 'token_endpoint' => self::ACME.'/protocol/openid-connect/token', 'jwks_uri' => self::ACME.'/protocol/openid-connect/certs']
                : ['issuer' => 'https://main.example.test/realms/synaplan'],
        ))), new NullLogger(), $container->get(OidcProviders::class)));

        $client->request('GET', '/api/v1/auth/providers');
        self::assertResponseIsSuccessful();
        $providers = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['providers'];
        self::assertContains('partner/acme', array_column($providers, 'id'));
        self::assertStringNotContainsString('test-partner-acme-secret', (string) $client->getResponse()->getContent());

        $client->request('GET', '/api/v1/auth/partner/acme/login');
        self::assertResponseStatusCodeSame(302);
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::ACME.'/protocol/openid-connect/auth?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame('synaplan', $query['client_id'] ?? null);
        self::assertStringEndsWith('/api/v1/auth/partner/acme/callback', (string) ($query['redirect_uri'] ?? ''));
    }

    public function testAPartnerSessionWhoseRefreshIsRefusedEndsWithItsAppRefreshToken(): void
    {
        $client = static::createClient();
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $user = new User();
        $user->setMail('partner-refresh-'.bin2hex(random_bytes(4)).'@partner.example.test');
        $user->setProviderId('keycloak');
        $user->setCreated(date('YmdHis'));
        $user->setUserDetails(['oidc_partner' => 'acme']);
        $user->setPaymentDetails([]);
        $em->persist($user);
        $em->flush();
        // The session began while the partner was on; no token is minted for it now.
        $appRefresh = bin2hex(random_bytes(32));
        $row = new Token();
        $row->setUser($user);
        $row->setType(TokenService::TYPE_REFRESH);
        $row->setToken($appRefresh);
        $row->setExpires(time() + 3600);
        $row->setUsed(false);
        $em->persist($row);
        $em->flush();
        $tokens = $container->get(TokenService::class);
        self::assertNotNull($tokens->validateRefreshToken($appRefresh));

        // The partner is not configured (turned off or removed).
        $client->getCookieJar()->set(new BrowserKitCookie(OidcTokenService::OIDC_REFRESH_COOKIE, 'partner-refresh'));
        $client->getCookieJar()->set(new BrowserKitCookie(OidcTokenService::OIDC_PROVIDER_COOKIE, 'partner/acme'));
        $client->getCookieJar()->set(new BrowserKitCookie(TokenService::REFRESH_COOKIE, $appRefresh));
        $client->request('POST', '/api/v1/auth/refresh');

        self::assertResponseStatusCodeSame(401);
        self::assertNull($tokens->validateRefreshToken($appRefresh), 'A kept copy of the app refresh cookie cannot bring the session back.');
    }

    public function testAPartnerThatGivesNoAnswerKeepsTheSessionAndItsAppRefreshToken(): void
    {
        $this->setVariable('OIDC_PARTNER_ISSUERS', (string) json_encode([[
            'slug' => 'acme',
            'name' => 'ACME Cloud',
            'issuer' => self::ACME,
            'clientId' => 'synaplan',
        ]]));
        $this->setVariable('OIDC_PARTNER_ACME_CLIENT_SECRET', 'test-partner-acme-secret');
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        // The partner's identity provider is down: its discovery document answers 503.
        $container->set(OidcDiscovery::class, new OidcDiscovery(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 503])),
            new NullLogger(),
            $container->get(OidcProviders::class),
        ));
        $appRefresh = $this->partnerSession($client);
        $client->request('POST', '/api/v1/auth/refresh');

        self::assertResponseStatusCodeSame(503);
        $answer = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(OidcProviderUnavailableException::ERROR_CODE, $answer['code'] ?? null);
        self::assertSame([], $client->getResponse()->headers->getCookies(), 'No cookie is cleared: the session waits for the partner.');
        self::assertNotNull($container->get(TokenService::class)->validateRefreshToken($appRefresh), 'An outage spends no token.');
    }

    public function testAPartnerWhoseKeysCannotBeReadAfterTheRefreshKeepsTheSessionAndItsNewTokens(): void
    {
        $this->setVariable('OIDC_PARTNER_ISSUERS', (string) json_encode([[
            'slug' => 'acme',
            'name' => 'ACME Cloud',
            'issuer' => self::ACME,
            'clientId' => 'synaplan',
        ]]));
        $this->setVariable('OIDC_PARTNER_ACME_CLIENT_SECRET', 'test-partner-acme-secret');
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        // The partner refreshes and may have spent the old refresh token; its signing keys answer 503.
        $http = new MockHttpClient(static fn (string $method, string $url): MockResponse => match (true) {
            self::ACME.'/.well-known/openid-configuration' === $url => new MockResponse((string) json_encode([
                'issuer' => self::ACME,
                'authorization_endpoint' => self::ACME.'/protocol/openid-connect/auth',
                'token_endpoint' => self::ACME.'/protocol/openid-connect/token',
                'jwks_uri' => self::ACME.'/protocol/openid-connect/certs',
            ])),
            str_ends_with($url, '/.well-known/openid-configuration') => new MockResponse((string) json_encode(['issuer' => 'https://main.example.test/realms/synaplan'])),
            self::ACME.'/protocol/openid-connect/token' === $url => new MockResponse((string) json_encode([
                'access_token' => self::unsignedJwt(),
                'refresh_token' => 'rotated-partner-refresh',
                'expires_in' => 300,
            ])),
            default => new MockResponse('', ['http_code' => 503]),
        });
        $providers = $container->get(OidcProviders::class);
        $container->set(OidcTokenService::class, new OidcTokenService(
            $http,
            $container->get(OidcSessionAccounts::class),
            new NullLogger(),
            new JwtValidator($http, new ArrayAdapter(), new NullLogger()),
            $container->get(AuthCookieFactory::class),
            $container->get(OidcAccessPolicy::class),
            $providers,
            new OidcDiscovery($http, new NullLogger(), $providers),
        ));

        $appRefresh = $this->partnerSession($client);
        $client->request('POST', '/api/v1/auth/refresh');

        self::assertResponseStatusCodeSame(503);
        $cookies = [];
        foreach ($client->getResponse()->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie;
        }
        self::assertSame('rotated-partner-refresh', ($cookies[OidcTokenService::OIDC_REFRESH_COOKIE] ?? null)?->getValue(), 'The rotated refresh token is kept for the next try.');
        foreach ($cookies as $name => $cookie) {
            self::assertFalse($cookie->isCleared(), $name.' is not cleared.');
        }
        self::assertNotNull($container->get(TokenService::class)->validateRefreshToken($appRefresh), 'An outage spends no token.');
    }

    public function testAPartnerRefreshWhoseNewTokenIsRefusedEndsTheSessionWithItsAppRefreshToken(): void
    {
        $this->setVariable('OIDC_PARTNER_ISSUERS', (string) json_encode([[
            'slug' => 'acme',
            'name' => 'ACME Cloud',
            'issuer' => self::ACME,
            'clientId' => 'synaplan',
        ]]));
        $this->setVariable('OIDC_PARTNER_ACME_CLIENT_SECRET', 'test-partner-acme-secret');
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        // The partner refreshes, but its keys do not verify the token it returns.
        $http = new MockHttpClient(static fn (string $method, string $url): MockResponse => match (true) {
            self::ACME.'/.well-known/openid-configuration' === $url => new MockResponse((string) json_encode([
                'issuer' => self::ACME,
                'authorization_endpoint' => self::ACME.'/protocol/openid-connect/auth',
                'token_endpoint' => self::ACME.'/protocol/openid-connect/token',
                'jwks_uri' => self::ACME.'/protocol/openid-connect/certs',
            ])),
            str_ends_with($url, '/.well-known/openid-configuration') => new MockResponse((string) json_encode(['issuer' => 'https://main.example.test/realms/synaplan'])),
            self::ACME.'/protocol/openid-connect/token' === $url => new MockResponse((string) json_encode([
                'access_token' => self::unsignedJwt(),
                'refresh_token' => 'rotated-partner-refresh',
                'expires_in' => 300,
            ])),
            self::ACME.'/protocol/openid-connect/certs' === $url => new MockResponse((string) json_encode(['keys' => [[
                'kty' => 'RSA',
                'use' => 'sig',
                'kid' => 'k1',
                'n' => 'xGOr-H7A-PWx8WqR7eRZYxH0O8sJkIXvXvw6O8r_HtFRiNw',
                'e' => 'AQAB',
            ]]])),
            default => new MockResponse('', ['http_code' => 404]),
        });
        $providers = $container->get(OidcProviders::class);
        $container->set(OidcTokenService::class, new OidcTokenService(
            $http,
            $container->get(OidcSessionAccounts::class),
            new NullLogger(),
            new JwtValidator($http, new ArrayAdapter(), new NullLogger()),
            $container->get(AuthCookieFactory::class),
            $container->get(OidcAccessPolicy::class),
            $providers,
            new OidcDiscovery($http, new NullLogger(), $providers),
        ));

        $appRefresh = $this->partnerSession($client);
        $client->request('POST', '/api/v1/auth/refresh');

        self::assertResponseStatusCodeSame(401);
        $answer = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OIDC_SESSION_EXPIRED', $answer['code'] ?? null);
        self::assertNull($container->get(TokenService::class)->validateRefreshToken($appRefresh), 'A kept copy of the app refresh cookie cannot bring the session back.');

        // The kept copy, sent without the partner's cookies, opens nothing.
        $client->getCookieJar()->clear();
        $client->getCookieJar()->set(new BrowserKitCookie(TokenService::REFRESH_COOKIE, $appRefresh));
        $client->request('POST', '/api/v1/auth/refresh');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAPartnersTokenInTheAuthorizationHeaderIsNoSessionBesideAnEmptyCookie(): void
    {
        // The partner is on, so its gate admits the account: only the token path decides.
        $this->setVariable('OIDC_PARTNER_ISSUERS', (string) json_encode([[
            'slug' => 'acme',
            'name' => 'ACME Cloud',
            'issuer' => self::ACME,
            'clientId' => 'synaplan',
        ]]));
        $this->setVariable('OIDC_PARTNER_ACME_CLIENT_SECRET', 'test-partner-acme-secret');
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        $account = $this->partnerAccount();
        // Any token the session path saw would be this partner account's.
        $tokens = $this->createStub(OidcTokenService::class);
        $tokens->method('getUserFromOidcToken')->willReturn($account);
        $tokens->method('validateBearerToken')->willReturn(null);
        $container->set(OidcTokenService::class, $tokens);

        $client->getCookieJar()->set(new BrowserKitCookie(OidcTokenService::OIDC_ACCESS_COOKIE, ''));
        $client->getCookieJar()->set(new BrowserKitCookie(OidcTokenService::OIDC_PROVIDER_COOKIE, 'partner/acme'));
        $client->request('GET', '/api/v1/auth/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::unsignedJwt()]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testASlugOutsideThePatternIsNoPartnerRoute(): void
    {
        static::createClient();
        $router = static::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        self::assertSame('auth_partner_login', $router->match('/api/v1/auth/partner/acme/login')['_route'] ?? null);
        self::assertSame('auth_partner_callback', $router->match('/api/v1/auth/partner/north-school/callback')['_route'] ?? null);
        foreach (['ACME', '-acme', 'acme-', 'ac_me', str_repeat('a', 33)] as $slug) {
            try {
                $route = $router->match('/api/v1/auth/partner/'.$slug.'/login')['_route'] ?? null;
            } catch (ResourceNotFoundException) {
                $route = null;
            }
            self::assertNull($route, $slug.' names no partner route');
        }
    }

    /**
     * A partner's account with an app refresh token, and the browser's
     * cookies of its session at the partner.
     *
     * @return string the app refresh token
     */
    private function partnerSession(KernelBrowser $client): string
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = $this->partnerAccount();
        $appRefresh = bin2hex(random_bytes(32));
        $row = new Token();
        $row->setUser($user);
        $row->setType(TokenService::TYPE_REFRESH);
        $row->setToken($appRefresh);
        $row->setExpires(time() + 3600);
        $row->setUsed(false);
        $em->persist($row);
        $em->flush();

        $client->getCookieJar()->set(new BrowserKitCookie(OidcTokenService::OIDC_REFRESH_COOKIE, 'partner-refresh'));
        $client->getCookieJar()->set(new BrowserKitCookie(OidcTokenService::OIDC_PROVIDER_COOKIE, 'partner/acme'));
        $client->getCookieJar()->set(new BrowserKitCookie(TokenService::REFRESH_COOKIE, $appRefresh));

        return $appRefresh;
    }

    private function partnerAccount(): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setMail('partner-'.bin2hex(random_bytes(4)).'@partner.example.test');
        $user->setProviderId('keycloak');
        $user->setCreated(date('YmdHis'));
        $user->setUserDetails(['oidc_partner' => 'acme']);
        $user->setPaymentDetails([]);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    /** A token in JWS form whose signature is never checked: the keys cannot be read. */
    private static function unsignedJwt(): string
    {
        $part = static fn (string $json): string => rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return $part('{"alg":"RS256","typ":"JWT","kid":"k1"}').'.'.$part('{"sub":"partner-subject"}').'.'.$part('not-a-signature');
    }

    private function setVariable(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
