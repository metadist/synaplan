<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Controller\KeycloakAuthController;
use App\Entity\ExternalIdentity;
use App\Entity\User;
use App\Model\AccountOrigin;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\ImpersonationService;
use App\Service\Auth\JwtValidator;
use App\Service\Auth\LoginBrowserBinding;
use App\Service\Auth\NativeAuthHandoffService;
use App\Service\Auth\OAuthLoginResponder;
use App\Service\Auth\OidcLoginState;
use App\Service\Auth\OidcPartnerAccounts;
use App\Service\Auth\OidcSignInAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcProviders;
use App\Service\Auth\TokenService;
use App\Service\OAuth\BrowserBoundState;
use App\Service\OidcUserService;
use App\Tests\Support\MainOidcFixture;
use App\Tests\Support\MemoryLevelGrants;
use App\Tests\Support\OidcFlowFixture;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Statement;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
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
 * Pins the install's own OIDC provider (key `keycloak`) before sign-in
 * partners exist, so every later step can prove it changed nothing for
 * the installs that run one provider today: Helm installs with one SSO,
 * openDesk, the vSAP integration and the other cloud roll-outs.
 *
 * Pinned elsewhere and not repeated here:
 * - joining an account by its verified or unstated email, refusing an
 *   unverified one and refusing an account of another provider
 *   ({@see \App\Tests\Unit\OidcUserServiceTest});
 * - ADMIN from `OIDC_ADMIN_ROLES` and its removal (same class);
 * - the issuer-scoped identity before the legacy `oidc_sub`
 *   ({@see \App\Tests\Unit\OidcUserServiceExternalIdentityTest});
 * - the audience of cookie and `Bearer` tokens
 *   ({@see \App\Tests\Service\OidcTokenServiceTest});
 * - the authorize redirect and its short state
 *   ({@see \App\Tests\Unit\Controller\KeycloakLoginStateTest}).
 */
final class MainOidcProviderTest extends TestCase
{
    use MainOidcFixture;
    use MemoryLevelGrants;

    /** Three segments, so the callback validates it locally like a real access token. */
    private const ACCESS_JWT = 'header.payload.signature';

    /** @var list<array{method: string, url: string, body: array<string, string>}> */
    private array $sent = [];

    public function testTheSessionFindsAnAccountFromBeforeIdentitiesByItsStoredSubject(): void
    {
        $account = $this->account(31, 'ada@example.test', ['oidc_sub' => 'kc-sub-1']);
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('find')->with(31)->willReturn($account);
        $users->expects(self::never())->method('findByOidcSignInName');
        $identities = $this->createMock(ExternalIdentityRepository::class);
        $identities->expects(self::once())->method('findOneByTriple')
            ->with('oidc:'.self::MAIN_ISSUER, '', 'kc-sub-1')
            ->willReturn(null);

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['sub' => 'kc-sub-1', 'iss' => self::MAIN_ISSUER, 'email' => 'other@example.test']),
            $this->connectionFinding(['BID' => 31], 'kc-sub-1'),
            $users,
            $identities,
        );

        self::assertSame($account, $service->getUserFromOidcToken('access', 'keycloak'));
    }

    public function testTheIssuerIdentityWinsOverAStoredSubjectOfAnotherAccount(): void
    {
        // Subjects are unique per issuer only. The sign-in resolves the
        // issuer's identity first, so the session has to open that account
        // and not the one an older sign-in stored the same subject on.
        $linked = $this->account(35, 'ada@example.test');
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('find')->with(35)->willReturn($linked);
        $identities = $this->createStub(ExternalIdentityRepository::class);
        $identities->method('findOneByTriple')
            ->willReturn((new ExternalIdentity())->setUserId(35)->setSource('oidc:'.self::MAIN_ISSUER)->setExternalId('kc-sub-1'));
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('prepare');

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['sub' => 'kc-sub-1', 'iss' => self::MAIN_ISSUER]),
            $connection,
            $users,
            $identities,
        );

        self::assertSame($linked, $service->getUserFromOidcToken('access', 'keycloak'));
    }

    public function testAnIdentityOfAnotherSubjectOpensNobodyAndNoOlderRowInItsPlace(): void
    {
        // The identity key ignores case: asking for kc-sub-1 returns the
        // identity of KC-SUB-1, which is account 35's. Account 36 still
        // stores kc-sub-1 from before identities existed. The token opens
        // neither: not the other subject's account, and not the older row
        // in its place, which is never asked.
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('find');
        $identities = $this->createStub(ExternalIdentityRepository::class);
        $identities->method('findOneByTriple')
            ->willReturn((new ExternalIdentity())->setUserId(35)->setSource('oidc:'.self::MAIN_ISSUER)->setExternalId('KC-SUB-1'));
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('prepare');

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['sub' => 'kc-sub-1', 'iss' => self::MAIN_ISSUER]),
            $connection,
            $users,
            $identities,
        );

        self::assertNull($service->getUserFromOidcToken('access', 'keycloak'));
    }

    public function testASubjectNoSignInLinkedOpensNoAccountByItsEmailOrUserName(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('findByOidcSignInName');

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['sub' => 'kc-sub-unknown', 'email' => 'ada@example.test', 'preferred_username' => 'ada.lovelace']),
            $this->connectionFinding(false, 'kc-sub-unknown'),
            $users,
        );

        self::assertNull($service->getUserFromOidcToken('access', 'keycloak'));
    }

    public function testAStoredSubjectThatDiffersInCaseIsAnotherSubject(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->account(31, 'ada@example.test', ['oidc_sub' => 'KC-SUB-1']));

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['sub' => 'kc-sub-1', 'email' => 'ada@example.test']),
            $this->connectionFinding(['BID' => 31], 'kc-sub-1'),
            $users,
        );

        self::assertNull($service->getUserFromOidcToken('access', 'keycloak'));
    }

    public function testTheIssuerIdentityFindsTheAccountAnotherSubjectSignedInToLast(): void
    {
        $account = $this->account(31, 'ada@example.test', ['oidc_sub' => 'kc-sub-2']);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($account);
        $identities = $this->createMock(ExternalIdentityRepository::class);
        $identities->expects(self::once())->method('findOneByTriple')
            ->with('oidc:'.self::MAIN_ISSUER, '', 'kc-sub-1')
            ->willReturn((new ExternalIdentity())->setUserId(31)->setSource('oidc:'.self::MAIN_ISSUER)->setExternalId('kc-sub-1'));

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['sub' => 'kc-sub-1', 'iss' => self::MAIN_ISSUER]),
            null,
            $users,
            $identities,
        );

        self::assertSame($account, $service->getUserFromOidcToken('access', 'keycloak'));
    }

    public function testATokenWithoutASubjectFindsTheAccountByTheEmailBeforeTheUserName(): void
    {
        $byMail = $this->account(32, 'ada@example.test', ['oidc_email' => 'Ada@Example.test']);
        $byName = $this->account(33, 'ada.lovelace@keycloak.local', ['oidc_username' => 'ada.lovelace']);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('prepare');

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['email' => 'ada@example.test', 'preferred_username' => 'ada.lovelace']),
            $connection,
            $this->usersSignedInAs($byMail, $byName),
        );

        self::assertSame($byMail, $service->getUserFromOidcToken('access', 'keycloak'));
    }

    public function testATokenWithoutASubjectAndEmailFindsTheAccountMadeForItsUserName(): void
    {
        // An account made without an address keeps a placeholder one.
        $byName = $this->account(33, 'grace@keycloak.local', ['oidc_username' => 'grace']);

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['preferred_username' => 'Grace']),
            null,
            $this->usersSignedInAs($byName),
        );

        self::assertSame($byName, $service->getUserFromOidcToken('access', 'keycloak'));
    }

    public function testATokenWithoutASubjectFindsTheAccountByTheAddressOfItsLastSignIn(): void
    {
        // The provider's address changed; the account keeps its own.
        $moved = $this->account(36, 'ada.old@example.test', ['oidc_email' => 'ada.new@example.test']);
        $holder = $this->account(37, 'ada.new@example.test');
        $holder->setProviderId('local');

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['email' => 'ada.new@example.test']),
            null,
            $this->usersSignedInAs($moved, $holder),
        );

        self::assertSame($moved, $service->getUserFromOidcToken('access', 'keycloak'));
    }

    public function testATokenWithoutASubjectOpensNobodyWhenTwoAccountsSignedInUnderItsName(): void
    {
        $first = $this->account(38, 'ada@example.test', ['oidc_email' => 'ada@example.test']);
        $second = $this->account(39, 'ada.second@example.test', ['oidc_email' => 'ada@example.test']);

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator(['email' => 'ada@example.test']),
            null,
            $this->usersSignedInAs($first, $second),
        );

        self::assertNull($service->getUserFromOidcToken('access', 'keycloak'));
    }

    /**
     * @param array<string, mixed>  $claims
     * @param array<string, string> $details
     */
    #[DataProvider('accountsATokenWithoutASubjectMayNotOpen')]
    public function testATokenWithoutASubjectOpensOnlyTheAccountThatSignedInUnderItsName(
        array $claims,
        string $providerId,
        array $details,
    ): void {
        $account = $this->account(34, 'ada@example.test', $details);
        $account->setProviderId($providerId);

        $service = $this->mainTokenService(
            $this->idp(),
            $this->validator($claims),
            null,
            $this->usersSignedInAs($account),
        );

        self::assertNull($service->getUserFromOidcToken('access', 'keycloak'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string, string>}>
     */
    public static function accountsATokenWithoutASubjectMayNotOpen(): iterable
    {
        $email = ['email' => 'ada@example.test'];

        yield 'an account with a password' => [$email, 'local', []];
        yield 'an account of another sign-in method that once stored the address' => [$email, 'google', ['oidc_email' => 'ada@example.test']];
        yield 'an account that never signed in through the provider' => [$email, 'keycloak', []];
        yield 'an account that last signed in under another address' => [$email, 'keycloak', ['oidc_email' => 'other@example.test']];
        yield 'an address the provider says is not verified' => [$email + ['email_verified' => false], 'keycloak', ['oidc_email' => 'ada@example.test']];
        yield 'an account a sign-in partner manages' => [$email, 'keycloak', ['oidc_email' => 'ada@example.test', 'oidc_partner' => 'northwind']];
        yield 'a user name that equals an address the account did not sign in with' => [
            ['preferred_username' => 'ada@example.test'], 'keycloak', ['oidc_email' => 'ada@example.test', 'oidc_username' => 'ada.lovelace'],
        ];
    }

    public function testARefreshPostsTheMainClientToTheMainTokenEndpoint(): void
    {
        $service = $this->mainTokenService($this->idp(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 300]));

        $tokens = $service->refreshOidcTokens('old-refresh', 'keycloak');

        self::assertSame('new-access', $tokens['access_token'] ?? null);
        $post = $this->sentTo(self::MAIN_ISSUER.'/protocol/openid-connect/token');
        self::assertSame('refresh_token', $post['grant_type'] ?? null);
        self::assertSame('old-refresh', $post['refresh_token'] ?? null);
        self::assertSame(self::MAIN_CLIENT_ID, $post['client_id'] ?? null);
        self::assertSame(self::MAIN_CLIENT_SECRET, $post['client_secret'] ?? null);
    }

    public function testTheLogoutAddressCarriesTheMainClientAndTheIdTokenHint(): void
    {
        $service = $this->mainTokenService($this->idp());

        $url = $service->getEndSessionUrl(self::FRONTEND_URL.'/login', 'keycloak', 'id-token-hint');

        self::assertIsString($url);
        self::assertStringStartsWith(self::MAIN_ISSUER.'/protocol/openid-connect/logout?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame(self::MAIN_CLIENT_ID, $query['client_id'] ?? null);
        self::assertSame('id-token-hint', $query['id_token_hint'] ?? null);
        self::assertSame(self::FRONTEND_URL.'/login', $query['post_logout_redirect_uri'] ?? null);
    }

    public function testRevocationSendsTheMainClient(): void
    {
        $service = $this->mainTokenService($this->idp());

        self::assertTrue($service->revokeOidcTokens('access', 'refresh', 'keycloak'));

        $posts = array_values(array_filter($this->sent, static fn (array $sent): bool => 'POST' === $sent['method']));
        self::assertCount(2, $posts);
        foreach ($posts as $post) {
            self::assertSame(self::MAIN_ISSUER.'/protocol/openid-connect/revoke', $post['url']);
            self::assertSame(self::MAIN_CLIENT_ID, $post['body']['client_id'] ?? null);
            self::assertSame(self::MAIN_CLIENT_SECRET, $post['body']['client_secret'] ?? null);
        }
    }

    public function testTheProvidersListKeepsItsFourEntries(): void
    {
        $answer = $this->providers($this->mainProvidersController());

        self::assertSame(['google', 'github', 'apple', 'keycloak'], array_column($answer, 'id'));
        $main = $answer[3];
        self::assertSame('Enterprise SSO', $main['name']);
        self::assertFalse($main['custom_label']);
        self::assertTrue($main['enabled']);
        self::assertSame('key', $main['icon']);
        self::assertFalse($main['auto_redirect']);
    }

    public function testWithoutTheMainProviderVariablesThereIsNoSingleSignOnButton(): void
    {
        $answer = $this->providers($this->mainProvidersController(withMainProvider: false));

        self::assertSame(['google', 'github', 'apple'], array_column($answer, 'id'));
    }

    public function testTheCallbackSignsInWithTheMainClientAndTheKeycloakCookies(): void
    {
        $http = $this->idp([
            'access_token' => self::ACCESS_JWT,
            'refresh_token' => 'kc-refresh',
            'id_token' => 'kc-id',
            'expires_in' => 300,
        ]);
        $account = $this->account(34, 'ada@example.test');
        $users = $this->createMock(OidcUserService::class);
        $users->expects(self::once())->method('findOrCreateFromClaims')
            ->with(self::callback(static fn (array $claims): bool => 'kc-sub-1' === $claims['sub']), 'kc-refresh', null)
            ->willReturn($account);
        $appTokens = $this->createStub(TokenService::class);
        $appTokens->method('generateAccessToken')->willReturn('app-access');
        $appTokens->method('generateRefreshToken')->willReturn('app-refresh');
        $state = $this->loginState();
        $controller = $this->mainKeycloakController(
            $http,
            $this->mainTokenService($http, $this->validator(['sub' => 'kc-sub-1', 'email' => 'ada@example.test'])),
            $users,
            $state,
            $appTokens,
        );

        $start = Request::create('/api/v1/auth/keycloak/login');
        $authorize = $controller->login($start);
        self::assertInstanceOf(RedirectResponse::class, $authorize);
        self::assertStringStartsWith(self::MAIN_ISSUER.'/protocol/openid-connect/auth?', $authorize->getTargetUrl());
        parse_str((string) parse_url($authorize->getTargetUrl(), PHP_URL_QUERY), $query);
        self::assertSame(self::MAIN_CLIENT_ID, $query['client_id'] ?? null);
        self::assertSame(self::APP_URL.'/api/v1/auth/keycloak/callback', $query['redirect_uri'] ?? null);
        $browser = $start->attributes->get(BrowserBoundState::COOKIE_ATTRIBUTE);
        self::assertInstanceOf(Cookie::class, $browser);

        $callback = Request::create('/api/v1/auth/keycloak/callback', 'GET', [
            'code' => 'auth-code',
            'state' => $query['state'] ?? '',
        ], [$browser->getName() => (string) $browser->getValue()]);
        $response = $controller->callback($callback);

        $exchange = $this->sentTo(self::MAIN_ISSUER.'/protocol/openid-connect/token');
        self::assertSame('authorization_code', $exchange['grant_type'] ?? null);
        self::assertSame('auth-code', $exchange['code'] ?? null);
        self::assertSame(self::MAIN_CLIENT_ID, $exchange['client_id'] ?? null);
        self::assertSame(self::MAIN_CLIENT_SECRET, $exchange['client_secret'] ?? null);
        self::assertSame(self::APP_URL.'/api/v1/auth/keycloak/callback', $exchange['redirect_uri'] ?? null);
        $verifier = $exchange['code_verifier'] ?? '';
        self::assertNotSame('', $verifier);
        self::assertSame('S256', $query['code_challenge_method'] ?? null);
        self::assertSame(
            $query['code_challenge'] ?? null,
            rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'The callback sends the verifier of the challenge the authorize request carried (RFC 7636).',
        );

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(self::FRONTEND_URL.'/auth/callback?success=true&provider=keycloak', $response->getTargetUrl());
        $cookies = $this->cookies($response);
        self::assertSame('keycloak', $cookies[OidcTokenService::OIDC_PROVIDER_COOKIE] ?? null);
        self::assertSame(self::ACCESS_JWT, $cookies[OidcTokenService::OIDC_ACCESS_COOKIE] ?? null);
        self::assertSame('kc-refresh', $cookies[OidcTokenService::OIDC_REFRESH_COOKIE] ?? null);
        self::assertSame('kc-id', $cookies[OidcTokenService::OIDC_ID_TOKEN_COOKIE] ?? null);
    }

    public function testAFailedCallbackKeepsItsAnswer(): void
    {
        $http = $this->idp(['access_token' => self::ACCESS_JWT, 'expires_in' => 300]);
        $users = $this->createMock(OidcUserService::class);
        $users->expects(self::never())->method('findOrCreateFromClaims');
        $state = $this->loginState();
        $controller = $this->answeringController($http, $this->mainProviders(), $state, $users);

        $start = Request::create('/api/v1/auth/keycloak/login');
        $authorize = $controller->login($start);
        self::assertInstanceOf(RedirectResponse::class, $authorize);
        parse_str((string) parse_url($authorize->getTargetUrl(), PHP_URL_QUERY), $query);
        $browser = $start->attributes->get(BrowserBoundState::COOKIE_ATTRIBUTE);
        self::assertInstanceOf(Cookie::class, $browser);
        $response = $controller->callback(Request::create('/api/v1/auth/keycloak/callback', 'GET', [
            'code' => 'auth-code',
            'state' => $query['state'] ?? '',
        ], [$browser->getName() => (string) $browser->getValue()]));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(
            self::FRONTEND_URL.'/auth/callback?error=Failed+to+authenticate+with+Keycloak&provider=keycloak',
            $response->getTargetUrl(),
            'A partner\'s failure names oidc_auth_failed; the main provider\'s answer stays as it was.',
        );
    }

    public function testTheNativeAppHearsThatTheProviderWasRemovedMidSignIn(): void
    {
        $http = $this->idp();
        $users = $this->createMock(OidcUserService::class);
        $users->expects(self::never())->method('findOrCreateFromClaims');
        $state = $this->loginState();
        $start = Request::create('/api/v1/auth/keycloak/login', 'GET', ['native' => '1']);
        $authorize = $this->answeringController($http, $this->mainProviders(), $state, $users)->login($start);
        self::assertInstanceOf(RedirectResponse::class, $authorize);
        parse_str((string) parse_url($authorize->getTargetUrl(), PHP_URL_QUERY), $query);

        // OIDC_DISCOVERY_URL was removed before the person came back.
        $response = $this->answeringController($http, OidcProvidersFixture::none(), $state, $users)->callback(
            Request::create('/api/v1/auth/keycloak/callback', 'GET', ['code' => 'auth-code', 'state' => $query['state'] ?? '']),
        );

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertStringStartsWith('com.synaplan.app://oauth/callback?', $response->getTargetUrl());
        self::assertStringContainsString('provider=keycloak', $response->getTargetUrl());
        self::assertSame([], array_values(array_filter($this->sent, static fn (array $sent): bool => 'POST' === $sent['method'])), 'No code exchange.');
    }

    public function testANewAccountKeepsTodaysShape(): void
    {
        $users = $this->createStub(UserRepository::class);
        $identities = $this->createMock(ExternalIdentityRepository::class);
        $identities->method('findOneByTriple')->willReturn(null);
        $identities->expects(self::once())->method('upsert')->with(35, 'oidc:'.self::MAIN_ISSUER, 'kc-sub-new');
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity): void {
            if ($entity instanceof User && null === $entity->getId()) {
                (new \ReflectionProperty(User::class, 'id'))->setValue($entity, 35);
            }
        });

        $user = $this->mainUserService($users, $em, $identities)->findOrCreateFromClaims([
            'iss' => self::MAIN_ISSUER,
            'sub' => 'kc-sub-new',
            'preferred_username' => 'grace',
        ]);

        self::assertSame('grace@keycloak.local', $user->getMail());
        self::assertSame('keycloak', $user->getProviderId());
        self::assertTrue($user->isManagedExternally());
        self::assertSame(AccountOrigin::Oidc, $user->getOrigin());
        self::assertSame(self::MAIN_ISSUER, $user->getOriginRef());
        self::assertTrue($user->isEmailVerified());
        $details = $user->getUserDetails();
        self::assertSame('kc-sub-new', $details['oidc_sub'] ?? null);
        self::assertNull($details['oidc_email'] ?? null);
        self::assertSame('grace', $details['oidc_username'] ?? null);
    }

    /**
     * A mock of the main provider that answers discovery, records every
     * request and answers token calls with `$tokens`.
     *
     * @param array<string, mixed> $tokens
     */
    private function idp(array $tokens = []): MockHttpClient
    {
        $this->sent = [];

        return new MockHttpClient(function (string $method, string $url, array $options) use ($tokens): ResponseInterface {
            $body = [];
            parse_str(is_string($options['body'] ?? null) ? $options['body'] : '', $body);
            $this->sent[] = ['method' => $method, 'url' => $url, 'body' => array_map('strval', $body)];

            if (str_ends_with($url, '/.well-known/openid-configuration')) {
                return new MockResponse((string) json_encode(self::mainDiscovery()));
            }

            return new MockResponse((string) json_encode($tokens));
        });
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function validator(array $claims): JwtValidator
    {
        $validator = $this->createStub(JwtValidator::class);
        $validator->method('validateToken')->willReturn($claims + ['iss' => self::MAIN_ISSUER, 'aud' => self::MAIN_CLIENT_ID]);

        return $validator;
    }

    /**
     * The database answers the `oidc_sub` lookup with `$row`, and only when
     * the query reads `oidc_sub` and binds `$subject` as `sub`.
     *
     * @param array<string, mixed>|false $row
     */
    private function connectionFinding(array|false $row, string $subject): Connection
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn($row);
        $statement = $this->createMock(Statement::class);
        $statement->expects(self::once())->method('bindValue')->with('sub', $subject);
        $statement->method('executeQuery')->willReturn($result);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('prepare')
            ->with(self::stringContains("JSON_EXTRACT(BUSERDETAILS, '$.oidc_sub')"))
            ->willReturn($statement);

        return $connection;
    }

    /**
     * Accounts found by what their last sign-in stored, without case, as
     * the repository's query finds them.
     */
    private function usersSignedInAs(User ...$accounts): UserRepository
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('findByOidcSignInName')->willReturnCallback(
            static fn (string $key, string $name): array => array_values(array_filter(
                $accounts,
                static fn (User $account): bool => mb_strtolower((string) ($account->getUserDetails()[$key] ?? '')) === mb_strtolower($name),
            )),
        );

        return $users;
    }

    /**
     * @return array<string, string>
     */
    private function sentTo(string $url): array
    {
        foreach ($this->sent as $sent) {
            if ('POST' === $sent['method'] && $url === $sent['url']) {
                return $sent['body'];
            }
        }
        self::fail('Nothing was posted to '.$url);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function providers(\App\Controller\AuthProvidersController $controller): array
    {
        $controller->setContainer(new \Symfony\Component\DependencyInjection\Container());
        $decoded = json_decode((string) $controller->getProviders()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $decoded['providers'];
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

    private function mainProviders(): OidcProviders
    {
        return OidcProvidersFixture::main(self::MAIN_ISSUER, self::MAIN_CLIENT_ID, self::MAIN_CLIENT_SECRET, '', self::MAIN_SCOPES);
    }

    /**
     * The main controller with the real responder, so its answers can be
     * read, and a token validator that accepts nothing.
     */
    private function answeringController(MockHttpClient $http, OidcProviders $providers, OidcLoginState $state, OidcUserService $users): KeycloakAuthController
    {
        $invalid = $this->createStub(JwtValidator::class);
        $invalid->method('validateToken')->willReturn(null);
        $tokens = $this->mainTokenService($http, $invalid);
        $appTokens = $this->createStub(TokenService::class);
        $impersonation = $this->createStub(ImpersonationService::class);
        $responder = new OAuthLoginResponder($appTokens, $impersonation, $this->createStub(NativeAuthHandoffService::class), self::FRONTEND_URL, 'com.synaplan.app');
        $flow = new OidcFlowFixture($http, $providers, $state, self::APP_URL, self::FRONTEND_URL);

        return $flow->keycloakController($flow->signIn(
            $tokens,
            new OidcSignInAccounts($users, $this->createStub(OidcPartnerAccounts::class)),
            $responder,
            $flow->session($tokens, $appTokens, $impersonation),
        ), $responder);
    }

    private function loginState(): OidcLoginState
    {
        return new OidcLoginState(
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            new LoginBrowserBinding(new AuthCookieFactory('test', self::FRONTEND_URL), new NullLogger()),
        );
    }

    /**
     * @param array<string, string> $details what the account's last sign-in stored
     */
    private function account(int $id, string $mail, array $details = []): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);
        $user->setMail($mail);
        $user->setProviderId('keycloak');
        $user->setUserDetails($details);
        $user->setPaymentDetails([]);

        return $user;
    }
}
