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
        );

        self::assertSame($account, $this->service($door, $account)->getUserFromRefreshedToken('a.b.c', 'partner/acme'));
    }

    public function testATokenARequestRenewedReachesThePartnerDoorToo(): void
    {
        $account = $this->account();
        $door = $this->createMock(PartnerSignInDoor::class);
        $door->expects(self::once())->method('refreshed')->with(self::anything(), $account, self::CLAIMS);

        self::assertSame($account, $this->service($door, $account)->getUserFromOidcToken('a.b.c', 'partner/acme', true));
    }

    public function testATokenThatWasNotRenewedIsNotReadForTheRole(): void
    {
        $account = $this->account();
        $door = $this->createMock(PartnerSignInDoor::class);
        $door->expects(self::never())->method('refreshed');

        self::assertSame($account, $this->service($door, $account)->getUserFromOidcToken('a.b.c', 'partner/acme'));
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

    private function service(PartnerSignInDoor $door, User $account): OidcTokenService
    {
        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            $issuer = str_starts_with($url, self::ACME) ? self::ACME : self::MAIN;

            return new MockResponse((string) json_encode([
                'issuer' => $issuer,
                'authorization_endpoint' => $issuer.'/auth',
                'token_endpoint' => $issuer.'/token',
                'jwks_uri' => $issuer.'/certs',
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
