<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Controller\AuthProvidersController;
use App\Controller\KeycloakAuthController;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\ImpersonationService;
use App\Service\Auth\JwtValidator;
use App\Service\Auth\OAuthLoginResponder;
use App\Service\Auth\OidcClaimResolver;
use App\Service\Auth\OidcLoginState;
use App\Service\Auth\OidcPartnerAccounts;
use App\Service\Auth\OidcSessionAccounts;
use App\Service\Auth\OidcSignInAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\TokenService;
use App\Service\Iam\DirectoryGroupSync;
use App\Service\ModelConfigService;
use App\Service\OidcUserService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The install's own OIDC provider, as the `OIDC_*` variables configure it
 * today, for tests that pin its behaviour.
 *
 * Every pinning test builds the services through these methods, so a change
 * to how the services receive the provider changes this trait only, and the
 * assertions stay as they are.
 */
trait MainOidcFixture
{
    private const MAIN_ISSUER = 'https://login.example.test/realms/synaplan';
    private const MAIN_CLIENT_ID = 'synaplan-app';
    private const MAIN_CLIENT_SECRET = 'test-main-client-secret';
    private const MAIN_SCOPES = 'openid email profile offline_access';
    private const APP_URL = 'https://api.example.test';
    private const FRONTEND_URL = 'https://app.example.test';

    /**
     * The discovery document the main provider answers.
     *
     * @return array<string, mixed>
     */
    private static function mainDiscovery(): array
    {
        return [
            'issuer' => self::MAIN_ISSUER,
            'authorization_endpoint' => self::MAIN_ISSUER.'/protocol/openid-connect/auth',
            'token_endpoint' => self::MAIN_ISSUER.'/protocol/openid-connect/token',
            'userinfo_endpoint' => self::MAIN_ISSUER.'/protocol/openid-connect/userinfo',
            'jwks_uri' => self::MAIN_ISSUER.'/protocol/openid-connect/certs',
            'end_session_endpoint' => self::MAIN_ISSUER.'/protocol/openid-connect/logout',
            'revocation_endpoint' => self::MAIN_ISSUER.'/protocol/openid-connect/revoke',
            'scopes_supported' => ['openid', 'email', 'profile', 'offline_access'],
        ];
    }

    private function mainTokenService(
        HttpClientInterface $http,
        ?JwtValidator $jwt = null,
        ?Connection $connection = null,
        ?UserRepository $users = null,
        ?ExternalIdentityRepository $identities = null,
    ): OidcTokenService {
        return new OidcTokenService(
            $http,
            new OidcSessionAccounts(
                $users ?? $this->createStub(UserRepository::class),
                $connection ?? $this->createStub(Connection::class),
                $identities ?? $this->createStub(ExternalIdentityRepository::class),
                new NullLogger(),
            ),
            new NullLogger(),
            $jwt ?? $this->createStub(JwtValidator::class),
            new AuthCookieFactory('test', self::FRONTEND_URL),
            OidcAccessPolicyFixture::open(),
            $providers = OidcProvidersFixture::main(self::MAIN_ISSUER, self::MAIN_CLIENT_ID, self::MAIN_CLIENT_SECRET),
            new OidcDiscovery($http, new NullLogger(), $providers),
        );
    }

    private function mainKeycloakController(
        HttpClientInterface $http,
        OidcTokenService $tokens,
        OidcUserService $users,
        OidcLoginState $state,
        TokenService $appTokens,
    ): KeycloakAuthController {
        $flow = new OidcFlowFixture(
            $http,
            OidcProvidersFixture::main(self::MAIN_ISSUER, self::MAIN_CLIENT_ID, self::MAIN_CLIENT_SECRET, '', self::MAIN_SCOPES),
            $state,
            self::APP_URL,
            self::FRONTEND_URL,
        );
        $responder = $this->createStub(OAuthLoginResponder::class);
        $signIn = $flow->signIn(
            $tokens,
            new OidcSignInAccounts($users, $this->createStub(OidcPartnerAccounts::class)),
            $responder,
            $flow->session($tokens, $appTokens, $this->createStub(ImpersonationService::class)),
        );

        return $flow->keycloakController($signIn, $responder);
    }

    /**
     * The account service with today's role rules. The test class also uses
     * {@see MemoryLevelGrants}.
     */
    private function mainUserService(
        UserRepository $users,
        EntityManagerInterface $em,
        ExternalIdentityRepository $identities,
        ?DirectoryGroupSync $groups = null,
    ): OidcUserService {
        if (null === $groups) {
            $groups = $this->createStub(DirectoryGroupSync::class);
            $groups->method('shouldRun')->willReturn(false);
        }

        $service = new OidcUserService(
            $users,
            $em,
            $this->createStub(ModelConfigService::class),
            new NullLogger(),
            $identities,
            new OidcClaimResolver(),
            $groups,
            OidcAccessPolicyFixture::open(),
            'admin,realm-admin,synaplan-admin,administrator',
            'realm_access.roles,resource_access.{client_id}.roles,groups',
            OidcProvidersFixture::main(self::MAIN_ISSUER, self::MAIN_CLIENT_ID, self::MAIN_CLIENT_SECRET),
        );
        $service->setLevelGrants($this->levelGrants());
        $service->setFirstSignInLock(FirstSignInLockFixture::inMemory());

        return $service;
    }

    /**
     * The providers list with every sign-in configured, the main provider
     * included, or with the main provider's variables left empty.
     */
    private function mainProvidersController(bool $withMainProvider = true): AuthProvidersController
    {
        return new AuthProvidersController(
            'google-client',
            'github-client',
            $withMainProvider
                ? OidcProvidersFixture::main(self::MAIN_ISSUER, self::MAIN_CLIENT_ID, self::MAIN_CLIENT_SECRET)
                : OidcProvidersFixture::none(),
            'false',
            'apple-client',
            '',
        );
    }
}
