<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Controller\AuthProvidersController;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\JwtValidator;
use App\Service\Auth\LoginBrowserBinding;
use App\Service\Auth\OidcLoginState;
use App\Service\Auth\OidcRequestToken;
use App\Service\Auth\OidcSessionAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use App\Tests\Support\OidcAccessPolicyFixture;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * What a sign-in partner may not do: be listed when it is not meant to be,
 * reach the paired cloud, be accepted as `Bearer`, or spend another
 * provider's login attempt.
 */
final class PartnerOidcGuardsTest extends TestCase
{
    private const MAIN = 'https://login.example.test/realms/synaplan';

    public function testOnlyListedPartnersThatAreOnBecomeButtons(): void
    {
        $controller = new AuthProvidersController('', '', $this->providers(), 'true', '', '');
        $controller->setContainer(new Container());
        $answer = json_decode((string) $controller->getProviders()->getContent(), true, 512, JSON_THROW_ON_ERROR)['providers'];

        self::assertSame(['keycloak', 'partner/acme'], array_column($answer, 'id'));
        self::assertTrue($answer[0]['auto_redirect'], 'OIDC_AUTO_REDIRECT stays with the main provider.');
        self::assertSame(
            ['id' => 'partner/acme', 'name' => 'ACME Cloud', 'custom_label' => true, 'enabled' => true, 'icon' => 'key'],
            $answer[1],
        );
    }

    public function testAPartnersTokenIsNeverAcceptedAsBearer(): void
    {
        $validator = $this->createMock(JwtValidator::class);
        $validator->expects(self::never())->method('validateToken');

        self::assertNull($this->tokenService($validator)->validateBearerToken('header.payload.signature', 'partner/acme'));
    }

    public function testAPartnersTokenNeverReachesThePairedCloud(): void
    {
        $oidc = $this->createMock(OidcTokenService::class);
        $oidc->expects(self::never())->method('getUserFromOidcToken');
        $oidc->expects(self::never())->method('refreshOidcTokens');
        $stack = new RequestStack();
        $stack->push(new Request(cookies: [
            OidcTokenService::OIDC_ACCESS_COOKIE => 'header.payload.signature',
            OidcTokenService::OIDC_REFRESH_COOKIE => 'partner-refresh',
            OidcTokenService::OIDC_PROVIDER_COOKIE => 'partner/acme',
        ]));

        self::assertNull((new OidcRequestToken($stack, $oidc))->accessTokenFor(7));
        self::assertNull((new OidcRequestToken($stack, $oidc))->accessTokenFor(7, true));
    }

    public function testALoginAttemptIsSpentOnlyByItsOwnProvider(): void
    {
        $state = $this->loginState(new ArrayAdapter());
        $verifier = str_repeat('v', 43);

        $forAcme = $state->issue(new Request(), $verifier, 'openid', true, null, 'partner/acme');
        self::assertNull($state->consume(new Request(), $forAcme, 'keycloak'));
        self::assertNull($state->consume(new Request(), $forAcme, 'partner/acme'), 'A refused attempt is spent.');

        $forMain = $state->issue(new Request(), $verifier, 'openid', true, null);
        self::assertNull($state->consume(new Request(), $forMain, 'partner/acme'));

        $again = $state->issue(new Request(), $verifier, 'openid', true, null, 'partner/acme');
        self::assertSame($verifier, $state->consume(new Request(), $again, 'partner/acme')['pkce_verifier'] ?? null);
    }

    public function testAnAttemptStoredBeforeTheKeyExistedBelongsToTheMainProvider(): void
    {
        $cache = new ArrayAdapter();
        $state = $this->loginState($cache);
        $stored = ['pkce_verifier' => str_repeat('v', 43), 'scopes' => 'openid', 'native' => true, 'language' => null, 'browser' => null];
        foreach (['0123456789abcdef0123456789abcdef', 'fedcba9876543210fedcba9876543210'] as $id) {
            $item = $cache->getItem('oidc_login_'.hash('sha256', $id));
            $cache->save($item->set($stored));
        }

        self::assertNull($state->consume(new Request(), '0123456789abcdef0123456789abcdef', 'partner/acme'));
        self::assertNotNull($state->consume(new Request(), 'fedcba9876543210fedcba9876543210'));
    }

    private function providers(): OidcProviders
    {
        return OidcProvidersFixture::withPartners(
            self::MAIN,
            OidcProvider::partner('acme', 'ACME Cloud', 'https://login.acme.example/realms/main', 'synaplan', 'test-partner-acme-secret', listed: true),
            OidcProvider::partner('hidden', 'Hidden', 'https://login.hidden.example/realms/main', 'synaplan', 'test-partner-hidden-secret'),
            OidcProvider::partner('quiet', 'Quiet', 'https://login.quiet.example/realms/main', 'synaplan', 'test-partner-quiet-secret', enabled: false, listed: true),
        );
    }

    private function tokenService(JwtValidator $validator): OidcTokenService
    {
        $http = new MockHttpClient();
        $providers = $this->providers();

        return new OidcTokenService(
            $http,
            new OidcSessionAccounts($this->createStub(UserRepository::class), $this->createStub(Connection::class), $this->createStub(ExternalIdentityRepository::class), new NullLogger()),
            new NullLogger(),
            $validator,
            new AuthCookieFactory('test', 'https://app.example.test'),
            OidcAccessPolicyFixture::open(),
            $providers,
            new OidcDiscovery($http, new NullLogger(), $providers),
        );
    }

    private function loginState(ArrayAdapter $cache): OidcLoginState
    {
        return new OidcLoginState(
            $cache,
            new LockFactory(new InMemoryStore()),
            new LoginBrowserBinding(new AuthCookieFactory('test', 'https://app.example.test'), new NullLogger()),
        );
    }
}
