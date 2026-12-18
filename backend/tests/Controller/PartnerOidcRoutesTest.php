<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\PartnerOidcController;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProviders;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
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
                ? ['issuer' => self::ACME, 'authorization_endpoint' => self::ACME.'/protocol/openid-connect/auth', 'token_endpoint' => self::ACME.'/protocol/openid-connect/token']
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

    private function setVariable(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
