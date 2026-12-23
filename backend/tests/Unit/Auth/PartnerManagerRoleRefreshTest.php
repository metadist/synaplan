<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Entity\ExternalIdentity;
use App\Entity\User;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\JwtValidator;
use App\Service\Auth\OidcSessionAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Iam\Partner\PartnerSignInDoor;
use App\Tests\Support\OidcAccessPolicyFixture;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A partner's manager role lives in its access token. Every token a refresh
 * returns is handed to the partner door whole, so a role the partner took
 * away ends here with the next token.
 */
final class PartnerManagerRoleRefreshTest extends TestCase
{
    private const MAIN = 'https://login.example.test/realms/synaplan';
    private const ACME = 'https://login.acme.example/realms/main';
    private const CLAIMS = [
        'sub' => 'acme-sub-1',
        'iss' => self::ACME,
        'realm_access' => ['roles' => ['synaplan-partner-admin']],
        'resource_access' => ['synaplan' => ['roles' => ['viewer']]],
    ];

    public function testARefreshedTokenReachesThePartnerDoorWithItsRoles(): void
    {
        $account = $this->account();
        $door = $this->createMock(PartnerSignInDoor::class);
        $door->expects(self::once())->method('refreshed')->with(
            self::callback(static fn (OidcProvider $provider): bool => 'acme' === $provider->slug),
            $account,
            self::CLAIMS,
        )->willReturn(true);

        self::assertSame($account, $this->service($door, $account)->getUserFromRefreshedToken('a.b.c', 'partner/acme'));
    }

    public function testASessionDoesNotGoOnWithARoleThatCouldNotBeEnded(): void
    {
        // The token no longer carries the manager role and the registry
        // could not write its end: the refresh names nobody, which ends
        // the session, instead of going on with the stored role.
        $account = $this->account();
        $door = $this->createStub(PartnerSignInDoor::class);
        $door->method('refreshed')->willReturn(false);

        self::assertNull($this->service($door, $account)->getUserFromRefreshedToken('a.b.c', 'partner/acme'));
        self::assertNull($this->service($door, $account)->getUserFromOidcToken('a.b.c', 'partner/acme', true));
        self::assertSame($account, $this->service($door, $account)->getUserFromOidcToken('a.b.c', 'partner/acme'), 'A request that renewed nothing asks no door.');
    }

    public function testATokenARequestRenewedReachesThePartnerDoorToo(): void
    {
        $account = $this->account();
        $door = $this->createMock(PartnerSignInDoor::class);
        $door->expects(self::once())->method('refreshed')->with(self::anything(), $account, self::CLAIMS)->willReturn(true);

        self::assertSame($account, $this->service($door, $account)->getUserFromOidcToken('a.b.c', 'partner/acme', true));
    }

    public function testATokenThatWasNotRenewedIsNotReadForTheRole(): void
    {
        $account = $this->account();
        $door = $this->createMock(PartnerSignInDoor::class);
        $door->expects(self::never())->method('refreshed');

        self::assertSame($account, $this->service($door, $account)->getUserFromOidcToken('a.b.c', 'partner/acme'));
    }

    public function testUserinfoAddsThePersonsProfileAndNeverARoleOrAGroup(): void
    {
        // The access token names no address and no user name, so the
        // sign-in asks userinfo. Only who the person is comes from there:
        // a refresh validates the access token alone, and a role it never
        // carried would end at the first refresh.
        $claims = $this->service($this->createStub(PartnerSignInDoor::class), $this->account())->resolveLoginClaims('a.b.c', 'partner/acme');

        self::assertIsArray($claims);
        self::assertSame('ada@acme.example', $claims['email']);
        self::assertTrue($claims['email_verified']);
        self::assertSame('ada', $claims['preferred_username']);
        self::assertSame(self::CLAIMS['realm_access'], $claims['realm_access'], 'The token\'s own roles stay.');
        self::assertSame(self::CLAIMS['sub'], $claims['sub']);
        self::assertArrayNotHasKey('roles', $claims);
        self::assertArrayNotHasKey('groups', $claims);
    }

    public function testUserinfoAboutAnotherSubjectAddsNothing(): void
    {
        // The profile is the one of the person the token names. An answer
        // about somebody else, or about nobody, gives the sign-in no
        // address and no name (OpenID Connect Core 1.0, section 5.3.2).
        $door = $this->createStub(PartnerSignInDoor::class);

        foreach (['another-sub', 'ACME-SUB-1', null] as $subject) {
            $claims = $this->service($door, $this->account(), $subject)->resolveLoginClaims('a.b.c', 'partner/acme');

            self::assertSame(self::CLAIMS, $claims, 'The token\'s claims alone, for a userinfo subject of '.var_export($subject, true));
        }
    }

    private function account(): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 7);
        $user->setMail('ada@acme.example');
        $user->setProviderId('keycloak');
        $user->setUserDetails(['oidc_partner' => 'acme']);
        $user->setPaymentDetails([]);

        return $user;
    }

    /**
     * @param string|null $userInfoSubject the subject the userinfo endpoint answers for; null for none
     */
    private function service(PartnerSignInDoor $door, User $account, ?string $userInfoSubject = self::CLAIMS['sub']): OidcTokenService
    {
        $http = new MockHttpClient(static function (string $method, string $url) use ($userInfoSubject): MockResponse {
            $issuer = str_starts_with($url, self::ACME) ? self::ACME : self::MAIN;
            if (str_ends_with($url, '/userinfo')) {
                return new MockResponse((string) json_encode(array_filter(['sub' => $userInfoSubject], is_string(...)) + [
                    'email' => 'ada@acme.example',
                    'email_verified' => true,
                    'preferred_username' => 'ada',
                    'roles' => ['synaplan-partner-admin'],
                    'groups' => ['staff'],
                ]));
            }

            return new MockResponse((string) json_encode([
                'issuer' => $issuer,
                'authorization_endpoint' => $issuer.'/auth',
                'token_endpoint' => $issuer.'/token',
                'jwks_uri' => $issuer.'/certs',
                'userinfo_endpoint' => $issuer.'/userinfo',
            ]));
        });
        $validator = $this->createStub(JwtValidator::class);
        $validator->method('validateToken')->willReturn(self::CLAIMS);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($account);
        $identities = $this->createStub(ExternalIdentityRepository::class);
        $identities->method('findOneByTriple')->willReturn(
            (new ExternalIdentity())->setUserId(7)->setSource('oidc:'.self::ACME)->setExternalId('acme-sub-1'),
        );
        $providers = OidcProvidersFixture::withPartners(
            self::MAIN,
            OidcProvider::partner('acme', 'ACME', self::ACME, 'synaplan', 'test-acme-secret', managerRole: 'synaplan-partner-admin'),
        );

        return new OidcTokenService(
            $http,
            new OidcSessionAccounts($users, $this->createStub(Connection::class), $identities, new NullLogger(), $door),
            new NullLogger(),
            $validator,
            new AuthCookieFactory('test', 'https://app.example.test'),
            OidcAccessPolicyFixture::open(),
            $providers,
            new OidcDiscovery($http, new NullLogger(), $providers),
        );
    }
}
