<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Controller\PartnerOidcController;
use App\Entity\User;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\ImpersonationService;
use App\Service\Auth\JwtValidator;
use App\Service\Auth\LoginBrowserBinding;
use App\Service\Auth\LoginState;
use App\Service\Auth\NativeAuthHandoffService;
use App\Service\Auth\OAuthLoginResponder;
use App\Service\Auth\OidcAccessDenialReason;
use App\Service\Auth\OidcAccessDeniedException;
use App\Service\Auth\OidcAuthorizeParams;
use App\Service\Auth\OidcLoginState;
use App\Service\Auth\OidcPartnerAccounts;
use App\Service\Auth\OidcSessionAccounts;
use App\Service\Auth\OidcSignInAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use App\Service\Auth\TokenService;
use App\Service\OAuth\BrowserBoundState;
use App\Service\OidcUserService;
use App\Tests\Support\OidcAccessPolicyFixture;
use App\Tests\Support\OidcFlowFixture;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A sign-in through a partner, from the login address to the browser
 * session: the partner's client and endpoints, a state only the partner's
 * own callback spends, a token only the partner's keys, issuer and audience
 * accept, and the partner's account rules.
 */
final class PartnerOidcFlowTest extends TestCase
{
    private const MAIN = 'https://login.example.test/realms/synaplan';
    private const ACME = 'https://login.acme.example/realms/main';
    private const BETA = 'https://login.beta.example/realms/main';
    private const QUIET = 'https://login.quiet.example/realms/main';
    private const APP_URL = 'https://api.example.test';
    private const FRONTEND_URL = 'https://app.example.test';
    private const ACCESS_JWT = 'header.payload.signature';

    /** @var list<array{method: string, url: string, body: array<string, string>}> */
    private array $sent = [];

    private OidcLoginState $state;

    /** Whether ACME's discovery document promises `iss` in its authorization response (RFC 9207). */
    private bool $acmePromisesIss = false;

    private OidcPartnerAccounts&MockObject $partnerAccounts;

    protected function setUp(): void
    {
        $this->sent = [];
        $this->acmePromisesIss = false;
        $this->state = new OidcLoginState(
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            new LoginBrowserBinding(new AuthCookieFactory('test', self::FRONTEND_URL), new NullLogger()),
        );
        $this->partnerAccounts = $this->createMock(OidcPartnerAccounts::class);
    }

    public function testTheLoginGoesToThePartnerWithItsClientPkceAndScopes(): void
    {
        $this->partnerAccounts->expects(self::never())->method('signIn');
        $start = Request::create('/api/v1/auth/partner/acme/login', 'GET', ['language' => 'de']);
        $response = $this->controller(mainParams: $this->mainHints())->login($start, 'acme');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertStringStartsWith(self::ACME.'/auth?', $response->getTargetUrl());
        $query = $this->query($response);
        self::assertSame('synaplan', $query['client_id'] ?? null);
        self::assertSame(self::APP_URL.'/api/v1/auth/partner/acme/callback', $query['redirect_uri'] ?? null);
        self::assertSame('code', $query['response_type'] ?? null);
        self::assertSame('openid email profile offline_access', $query['scope'] ?? null);
        self::assertSame('S256', $query['code_challenge_method'] ?? null);
        self::assertMatchesRegularExpression('/^'.OidcLoginState::ID_PATTERN.'$/', (string) ($query['state'] ?? ''));
        self::assertArrayNotHasKey('audience', $query, 'The audience is the client; nothing extra is asked for.');
        self::assertArrayNotHasKey('org_code', $query, 'The main provider\'s organisation hint is not sent to a partner.');
    }

    public function testTheMainProvidersHintsGoOnlyToTheMainProvider(): void
    {
        $this->partnerAccounts->expects(self::never())->method('signIn');
        $providers = $this->providers();
        $flow = new OidcFlowFixture($this->identityProviders(), $providers, $this->state, self::APP_URL, self::FRONTEND_URL);
        $authorize = $flow->authorize($this->mainHints());
        $main = $providers->get(OidcProvider::MAIN_KEY);
        $acme = $providers->get('partner/acme');
        self::assertNotNull($main);
        self::assertNotNull($acme);

        $toMain = $this->queryOf($authorize->url(Request::create('/api/v1/auth/keycloak/login'), $main));
        $toAcme = $this->queryOf($authorize->url(Request::create('/api/v1/auth/partner/acme/login'), $acme));

        self::assertSame('main-api', $toMain['audience'] ?? null);
        self::assertSame('org-main', $toMain['org_code'] ?? null);
        self::assertArrayNotHasKey('audience', $toAcme);
        self::assertArrayNotHasKey('org_code', $toAcme);
    }

    public function testACallbackSignsInByThePartnersRulesWithThePartnersClient(): void
    {
        $account = $this->partnerAccount(51);
        $this->partnerAccounts->expects(self::once())->method('signIn')
            ->with(
                self::callback(static fn (OidcProvider $partner): bool => 'partner/acme' === $partner->key),
                self::callback(static fn (array $claims): bool => 'acme-sub-1' === $claims['sub']),
                'de',
            )
            ->willReturn($account);
        $controller = $this->controller();

        $response = $this->finish($controller, 'acme', 'acme', ['language' => 'de']);

        $exchange = $this->sentTo(self::ACME.'/token');
        self::assertSame('synaplan', $exchange['client_id'] ?? null);
        self::assertSame('test-partner-acme-secret', $exchange['client_secret'] ?? null);
        self::assertSame(self::APP_URL.'/api/v1/auth/partner/acme/callback', $exchange['redirect_uri'] ?? null);
        self::assertSame('auth-code', $exchange['code'] ?? null);
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(self::FRONTEND_URL.'/auth/callback?success=true&provider=partner%2Facme', $response->getTargetUrl());
        $cookies = $this->cookies($response);
        self::assertSame('partner/acme', $cookies[OidcTokenService::OIDC_PROVIDER_COOKIE] ?? null);
        self::assertSame(self::ACCESS_JWT, $cookies[OidcTokenService::OIDC_ACCESS_COOKIE] ?? null);
        self::assertSame('acme-refresh', $cookies[OidcTokenService::OIDC_REFRESH_COOKIE] ?? null);
    }

    /**
     * An install without `OIDC_DISCOVERY_URL` (password and social sign-in
     * only) takes partners as well: nothing in a partner's sign-in asks for
     * the main provider.
     */
    public function testAPartnerSignsInOnAnInstallWithoutAMainProvider(): void
    {
        $this->partnerAccounts->expects(self::once())->method('signIn')->willReturn($this->partnerAccount(53));

        $response = $this->finish($this->controller(withMain: false), 'acme', 'acme');

        self::assertSame(self::FRONTEND_URL.'/auth/callback?success=true&provider=partner%2Facme', $this->location($response));
        $cookies = $this->cookies($response);
        self::assertSame('partner/acme', $cookies[OidcTokenService::OIDC_PROVIDER_COOKIE] ?? null);
        self::assertSame('acme-refresh', $cookies[OidcTokenService::OIDC_REFRESH_COOKIE] ?? null);
        foreach ($this->sent as $sent) {
            self::assertStringStartsWith(self::ACME, $sent['url'], 'Only the partner is asked.');
        }
    }

    public function testAStateIssuedForOnePartnerIsRefusedOnAnothersCallback(): void
    {
        $this->partnerAccounts->expects(self::never())->method('signIn');

        $response = $this->finish($this->controller(), 'acme', 'beta');

        self::assertStringContainsString('error_code='.LoginState::RESTART_CODE, $this->location($response));
        self::assertSame([], $this->posts(), 'No code is exchanged.');
    }

    public function testACodeFromAnotherIssuerIsNotSentToThePartner(): void
    {
        $this->partnerAccounts->expects(self::never())->method('signIn');

        // RFC 9207: the main provider answered on ACME's callback (a mix-up).
        $response = $this->finish($this->controller(), 'acme', 'acme', [], self::MAIN);

        self::assertStringContainsString('error=Failed+to+authenticate+with+the+sign-in+partner', $this->location($response));
        self::assertSame('oidc_auth_failed', $this->query($response)['error_code'] ?? null, 'The callback page translates the code.');
        self::assertSame([], $this->posts(), 'The code never reaches the partner\'s token endpoint.');
    }

    public function testAnAnswerWithoutTheIssuerThePartnerPromisedIsRefused(): void
    {
        $this->partnerAccounts->expects(self::never())->method('signIn');
        $this->acmePromisesIss = true;

        $response = $this->finish($this->controller(), 'acme', 'acme');

        self::assertStringContainsString('error=Failed+to+authenticate+with+the+sign-in+partner', $this->location($response));
        self::assertSame([], $this->posts());
    }

    public function testAnAnswerThatNamesThePartnersIssuerSignsIn(): void
    {
        $this->partnerAccounts->expects(self::once())->method('signIn')->willReturn($this->partnerAccount(53));
        $this->acmePromisesIss = true;

        $response = $this->finish($this->controller(), 'acme', 'acme', [], self::ACME);

        self::assertSame(self::FRONTEND_URL.'/auth/callback?success=true&provider=partner%2Facme', $this->location($response));
    }

    public function testATokenOfOnePartnerIsRefusedOnAnothersCallback(): void
    {
        $this->partnerAccounts->expects(self::never())->method('signIn');
        // Beta's token endpoint hands out a token signed by ACME.
        $controller = $this->controller(signedBy: ['beta' => self::ACME]);

        $response = $this->finish($controller, 'beta', 'beta');

        self::assertStringContainsString('error=Failed+to+authenticate+with+the+sign-in+partner', $this->location($response));
        self::assertSame('oidc_auth_failed', $this->query($response)['error_code'] ?? null);
        self::assertArrayNotHasKey(OidcTokenService::OIDC_ACCESS_COOKIE, $this->cookies($response));
    }

    public function testATokenForAnotherAudienceIsRefused(): void
    {
        $this->partnerAccounts->expects(self::never())->method('signIn');
        $controller = $this->controller(audience: 'another-client');

        $response = $this->finish($controller, 'acme', 'acme');

        self::assertStringContainsString('error=Failed+to+authenticate+with+the+sign-in+partner', $this->location($response));
    }

    public function testAnUnknownAndATurnedOffPartnerGetTheSameAnswer(): void
    {
        $controller = $this->controller();
        $this->partnerAccounts->expects(self::never())->method('signIn');

        $unknown = $controller->login(Request::create('/api/v1/auth/partner/nobody/login'), 'nobody');
        $off = $controller->login(Request::create('/api/v1/auth/partner/quiet/login'), 'quiet');
        $offCallback = $controller->callback(Request::create('/api/v1/auth/partner/quiet/callback', 'GET', ['code' => 'c', 'state' => str_repeat('a', 32)]), 'quiet');

        foreach ([$unknown, $off, $offCallback] as $response) {
            self::assertStringContainsString('error_code='.PartnerOidcController::UNAVAILABLE_CODE, $this->location($response));
        }
        self::assertSame(
            str_replace('nobody', 'quiet', $this->location($unknown)),
            $this->location($off),
            'Nothing tells an unknown partner from one that is turned off.',
        );
        self::assertSame([], $this->sent, 'No provider is asked.');
    }

    public function testTheNativeAppHearsThatThePartnerWasTurnedOffMidSignIn(): void
    {
        $this->partnerAccounts->expects(self::never())->method('signIn');
        $start = Request::create('/api/v1/auth/partner/quiet/login', 'GET', ['native' => '1']);
        $state = $this->query($this->controller(quietOn: true)->login($start, 'quiet'))['state'] ?? '';

        $response = $this->controller()->callback(Request::create('/api/v1/auth/partner/quiet/callback', 'GET', ['code' => 'c', 'state' => $state]), 'quiet');

        self::assertStringStartsWith('com.synaplan.app://oauth/callback?', $this->location($response));
        self::assertStringContainsString('error_code='.PartnerOidcController::UNAVAILABLE_CODE, $this->location($response));
        self::assertSame([], $this->posts());
    }

    public function testARefusalByThePartnersRulesIsTheGenericAnswer(): void
    {
        $this->partnerAccounts->expects(self::once())->method('signIn')->willThrowException(new OidcAccessDeniedException(OidcAccessDenialReason::EmailInUse));

        $response = $this->finish($this->controller(), 'acme', 'acme');

        self::assertStringContainsString('error_code='.OidcAccessDeniedException::ERROR_CODE, $this->location($response));
        self::assertStringNotContainsString('email', strtolower(urldecode($this->location($response))));
    }

    public function testTheNativeAppGetsItsHandoff(): void
    {
        $this->partnerAccounts->expects(self::once())->method('signIn')->willReturn($this->partnerAccount(52));

        $controller = $this->controller();
        $start = Request::create('/api/v1/auth/partner/acme/login', 'GET', ['native' => '1']);
        $state = $this->query($controller->login($start, 'acme'))['state'] ?? '';
        $response = $controller->callback(Request::create('/api/v1/auth/partner/acme/callback', 'GET', ['code' => 'auth-code', 'state' => $state]), 'acme');

        self::assertStringStartsWith('com.synaplan.app://oauth/callback?', $this->location($response));
        self::assertStringContainsString('provider=partner%2Facme', $this->location($response));
        self::assertStringContainsString('handoff=handoff-1', $this->location($response));
    }

    /**
     * Starts at `$from`'s login in one browser and returns there on `$to`'s
     * callback. The browser holds its binding under `$to`'s name as well, so
     * only the provider the state belongs to can tell the two apart.
     *
     * @param array<string, string> $login
     * @param string|null           $iss   the issuer the authorization response names (RFC 9207)
     */
    private function finish(PartnerOidcController $controller, string $from, string $to, array $login = [], ?string $iss = null): Response
    {
        $start = Request::create('/api/v1/auth/partner/'.$from.'/login', 'GET', $login);
        $state = $this->query($controller->login($start, $from))['state'] ?? '';
        $browser = $start->attributes->get(BrowserBoundState::COOKIE_ATTRIBUTE);
        self::assertInstanceOf(Cookie::class, $browser);
        $query = ['code' => 'auth-code', 'state' => $state];
        if (null !== $iss) {
            $query['iss'] = $iss;
        }

        return $controller->callback(Request::create(
            '/api/v1/auth/partner/'.$to.'/callback',
            'GET',
            $query,
            [$browser->getName() => (string) $browser->getValue(), 'login_flow_partner'.$to => (string) $browser->getValue()],
        ), $to);
    }

    /**
     * @param array<string, string> $signedBy the issuer whose keys signed each partner's token (default: its own)
     */
    private function controller(array $signedBy = [], string $audience = 'synaplan', ?OidcAuthorizeParams $mainParams = null, bool $quietOn = false, bool $withMain = true): PartnerOidcController
    {
        $providers = $this->providers($quietOn, $withMain);
        $http = $this->identityProviders();
        $validator = $this->createStub(JwtValidator::class);
        $validator->method('validateToken')->willReturnCallback(
            static function (string $token, string $jwksUri, string $issuer, ?string $expectedAudience) use ($signedBy, $audience): ?array {
                $slug = 1 === preg_match('#//login\.([a-z]+)\.#', $jwksUri, $m) ? $m[1] : '';
                $signer = $signedBy[$slug] ?? $issuer;
                if (!str_starts_with($jwksUri, $signer) || $expectedAudience !== $audience) {
                    return null;
                }

                return ['iss' => $signer, 'aud' => $audience, 'sub' => $slug.'-sub-1', 'email' => 'person@'.$slug.'.example'];
            },
        );
        $oidcTokens = new OidcTokenService(
            $http,
            new OidcSessionAccounts($this->createStub(UserRepository::class), $this->createStub(Connection::class), $this->createStub(ExternalIdentityRepository::class), new NullLogger()),
            new NullLogger(),
            $validator,
            new AuthCookieFactory('test', self::FRONTEND_URL),
            OidcAccessPolicyFixture::open(),
            $providers,
            new OidcDiscovery($http, new NullLogger(), $providers),
        );
        $appTokens = $this->createStub(TokenService::class);
        $appTokens->method('generateAccessToken')->willReturn('app-access');
        $appTokens->method('generateRefreshToken')->willReturn('app-refresh');
        $handoff = $this->createStub(NativeAuthHandoffService::class);
        $handoff->method('generate')->willReturn('handoff-1');
        $impersonation = $this->createStub(ImpersonationService::class);
        $responder = new OAuthLoginResponder($appTokens, $impersonation, $handoff, self::FRONTEND_URL, 'com.synaplan.app');

        $flow = new OidcFlowFixture($http, $providers, $this->state, self::APP_URL, self::FRONTEND_URL);

        return $flow->partnerController(
            $flow->signIn(
                $oidcTokens,
                new OidcSignInAccounts($this->createStub(OidcUserService::class), $this->partnerAccounts),
                $responder,
                $flow->session($oidcTokens, $appTokens, $impersonation),
            ),
            $responder,
            $mainParams,
        );
    }

    /** The main provider's audience and organisation hint, as `OIDC_BEARER_AUDIENCE` and `OIDC_ORG_CODE` set them. */
    private function mainHints(): OidcAuthorizeParams
    {
        return new OidcAuthorizeParams(OidcAccessPolicyFixture::with(orgCode: 'org-main'), 'main-api');
    }

    private function providers(bool $quietOn = false, bool $withMain = true): OidcProviders
    {
        return OidcProvidersFixture::withPartners(
            $withMain ? self::MAIN : '',
            OidcProvider::partner('acme', 'ACME', self::ACME, 'synaplan', 'test-partner-acme-secret'),
            OidcProvider::partner('beta', 'Beta', self::BETA, 'synaplan', 'test-partner-beta-secret'),
            OidcProvider::partner('quiet', 'Quiet', self::QUIET, 'synaplan', 'test-partner-quiet-secret', enabled: $quietOn),
        );
    }

    /** Each issuer serves its discovery document and a token endpoint. */
    private function identityProviders(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = [];
            parse_str(is_string($options['body'] ?? null) ? $options['body'] : '', $body);
            $this->sent[] = ['method' => $method, 'url' => $url, 'body' => array_map('strval', $body)];

            foreach ([self::MAIN, self::ACME, self::BETA, self::QUIET] as $issuer) {
                if ($url === $issuer.'/.well-known/openid-configuration') {
                    return new MockResponse((string) json_encode([
                        'issuer' => $issuer,
                        'authorization_endpoint' => $issuer.'/auth',
                        'token_endpoint' => $issuer.'/token',
                        'jwks_uri' => $issuer.'/certs',
                        'authorization_response_iss_parameter_supported' => self::ACME === $issuer && $this->acmePromisesIss,
                    ]));
                }
                if ($url === $issuer.'/token') {
                    $slug = 1 === preg_match('#//login\.([a-z]+)\.#', $issuer, $m) ? $m[1] : 'main';

                    return new MockResponse((string) json_encode([
                        'access_token' => self::ACCESS_JWT,
                        'refresh_token' => $slug.'-refresh',
                        'id_token' => $slug.'-id',
                        'expires_in' => 300,
                    ]));
                }
            }

            return new MockResponse('', ['http_code' => 404]);
        });
    }

    private function partnerAccount(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);
        $user->setMail('person@acme.example');
        $user->setProviderId('keycloak');
        $user->setUserDetails(['oidc_partner' => 'acme']);
        $user->setPaymentDetails([]);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function query(Response $response): array
    {
        return $this->queryOf($this->location($response));
    }

    /**
     * @return array<string, mixed>
     */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    private function location(Response $response): string
    {
        self::assertInstanceOf(RedirectResponse::class, $response);

        return $response->getTargetUrl();
    }

    /**
     * @return array<string, string>
     */
    private function cookies(Response $response): array
    {
        $values = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $values[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $values;
    }

    /**
     * @return list<array{method: string, url: string, body: array<string, string>}>
     */
    private function posts(): array
    {
        return array_values(array_filter($this->sent, static fn (array $sent): bool => 'POST' === $sent['method']));
    }

    /**
     * @return array<string, string>
     */
    private function sentTo(string $url): array
    {
        foreach ($this->posts() as $sent) {
            if ($url === $sent['url']) {
                return $sent['body'];
            }
        }
        self::fail('Nothing was posted to '.$url);
    }
}
