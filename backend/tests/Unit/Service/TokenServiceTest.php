<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Token;
use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Model\AccountOrigin;
use App\Repository\TokenRepository;
use App\Repository\UserRepository;
use App\Security\AccountSignInRefused;
use App\Security\LocalTestAccountGate;
use App\Service\Auth\AccountActivityRecorder;
use App\Service\Auth\AuthCookieFactory;
use App\Service\Auth\Provider\PartnerAccountGate;
use App\Service\Auth\TokenService;
use App\Service\Client\ClientContextResolver;
use App\Tests\Support\OidcProvidersFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Unit tests for {@see TokenService}.
 *
 * Login sessions are HMAC-signed access cookies plus a DB-backed refresh
 * token. A process restart must not invalidate either: the access cookie
 * is signed with the injected APP_SECRET (not $_ENV), and the refresh
 * row lives in MariaDB with a 30-day sliding expiry.
 */
final class TokenServiceTest extends TestCase
{
    private const SECRET_A = 'unit-test-secret-a';
    private const SECRET_B = 'unit-test-secret-b';

    public function testASuspendedAccountIsNotMintedAToken(): void
    {
        $this->expectException(AccountSignInRefused::class);

        $this->makeService(self::SECRET_A)->generateAccessToken($this->makeUser(User::ACCOUNT_STATUS_SUSPENDED));
    }

    public function testAnAccountWhosePartnerIsGoneIsNotMintedAToken(): void
    {
        $user = $this->makeUser();
        $user->method('getOidcPartner')->willReturn('alpha');
        $service = $this->makeService(self::SECRET_A);

        self::assertFalse($service->maySignIn($user));
        $this->expectException(AccountSignInRefused::class);
        $service->generateRefreshToken($user);
    }

    public function testALocalTestAccountIsNotMintedATokenOutsideADevelopmentInstall(): void
    {
        $user = $this->makeLocalTestUser();
        $service = $this->makeService(self::SECRET_A);

        self::assertFalse($service->maySignIn($user));
        $this->expectException(AccountSignInRefused::class);
        $service->generateAccessToken($user);
    }

    public function testALocalTestAccountSignsInOnADevelopmentInstall(): void
    {
        $user = $this->makeLocalTestUser();
        $service = $this->makeService(self::SECRET_A, environment: LocalTestAccountGate::ENVIRONMENT);

        self::assertTrue($service->maySignIn($user));
        self::assertNotSame('', $service->generateAccessToken($user));
    }

    public function testAPendingPaymentAccountCanStillBeMintedAToken(): void
    {
        $token = $this->makeService(self::SECRET_A)->generateAccessToken(
            $this->makeUser(User::ACCOUNT_STATUS_PENDING_PAYMENT),
        );

        self::assertNotSame('', $token);
    }

    public function testRefreshTokenTtlIsThirtyDays(): void
    {
        self::assertSame(30 * 86400, TokenService::REFRESH_TOKEN_TTL);
    }

    public function testAccessTokenRoundTripUsesInjectedSecret(): void
    {
        $service = $this->makeService(self::SECRET_A);
        $token = $service->generateAccessToken($this->makeUser());

        $payload = $service->validateAccessToken($token);

        self::assertNotNull($payload);
        self::assertSame(7, $payload['user_id']);
        self::assertSame(TokenService::TYPE_ACCESS, $payload['type']);
    }

    public function testAccessTokenSignedWithADifferentSecretIsRejected(): void
    {
        $minted = $this->makeService(self::SECRET_A)->generateAccessToken($this->makeUser());

        self::assertNull($this->makeService(self::SECRET_B)->validateAccessToken($minted));
    }

    public function testRefreshTokensSlidesExpiryForward(): void
    {
        $user = $this->makeUser();
        $refresh = new Token();
        $refresh->setUser($user);
        $refresh->setType(TokenService::TYPE_REFRESH);
        $refresh->setToken('refresh-abc');
        $refresh->setExpires(time() + 3600);
        $refresh->setUsed(false);

        $tokenRepository = $this->createMock(TokenRepository::class);
        $tokenRepository->method('findValidToken')->willReturn($refresh);
        $tokenRepository->expects(self::once())
            ->method('save')
            ->with(self::callback(static function (Token $token): bool {
                $remaining = $token->getExpires() - time();

                return $remaining >= TokenService::REFRESH_TOKEN_TTL - 2
                    && $remaining <= TokenService::REFRESH_TOKEN_TTL;
            }));

        $service = $this->makeService(self::SECRET_A, $tokenRepository);
        $result = $service->refreshTokens('refresh-abc');

        self::assertNotNull($result);
        self::assertArrayHasKey('access_token', $result);
        self::assertSame($user, $result['user']);
        self::assertSame('refresh-abc', $result['refresh_token']);
        self::assertNotNull($service->validateAccessToken($result['access_token']));
    }

    public function testRefreshTokensRefusesSuspendedUserAndDoesNotSlideExpiry(): void
    {
        $user = $this->makeUser(User::ACCOUNT_STATUS_SUSPENDED);
        $originalExpiry = time() + 3600;
        $refresh = new Token();
        $refresh->setUser($user);
        $refresh->setType(TokenService::TYPE_REFRESH);
        $refresh->setToken('refresh-suspended');
        $refresh->setExpires($originalExpiry);
        $refresh->setUsed(false);

        $tokenRepository = $this->createMock(TokenRepository::class);
        $tokenRepository->method('findValidToken')->willReturn($refresh);
        $tokenRepository->expects(self::never())->method('save');

        $service = $this->makeService(self::SECRET_A, $tokenRepository);

        self::assertNull($service->refreshTokens('refresh-suspended'));
        self::assertSame($originalExpiry, $refresh->getExpires());
    }

    public function testRefreshTokensRefusesAnAccountWhosePartnerIsGoneAndSpendsTheToken(): void
    {
        $user = $this->makeUser();
        $user->method('getOidcPartner')->willReturn('alpha');
        $originalExpiry = time() + 3600;
        $refresh = new Token();
        $refresh->setUser($user);
        $refresh->setType(TokenService::TYPE_REFRESH);
        $refresh->setToken('refresh-partner');
        $refresh->setExpires($originalExpiry);
        $refresh->setUsed(false);

        $tokenRepository = $this->createMock(TokenRepository::class);
        $tokenRepository->method('findValidToken')->willReturn($refresh);
        $tokenRepository->expects(self::never())->method('save');
        $tokenRepository->expects(self::once())->method('markAsUsed')->with($refresh);

        $service = $this->makeService(self::SECRET_A, $tokenRepository);

        self::assertNull($service->refreshTokens('refresh-partner'));
        self::assertSame($originalExpiry, $refresh->getExpires());
    }

    public function testRefreshTokensRefusesALocalTestAccountOutsideADevelopmentInstallAndSpendsTheToken(): void
    {
        $user = $this->makeLocalTestUser();
        $originalExpiry = time() + 3600;
        $refresh = new Token();
        $refresh->setUser($user);
        $refresh->setType(TokenService::TYPE_REFRESH);
        $refresh->setToken('refresh-local-test');
        $refresh->setExpires($originalExpiry);
        $refresh->setUsed(false);

        $tokenRepository = $this->createMock(TokenRepository::class);
        $tokenRepository->method('findValidToken')->willReturn($refresh);
        $tokenRepository->expects(self::never())->method('save');
        $tokenRepository->expects(self::once())->method('markAsUsed')->with($refresh);

        $service = $this->makeService(self::SECRET_A, $tokenRepository);

        self::assertNull($service->refreshTokens('refresh-local-test'));
        self::assertSame($originalExpiry, $refresh->getExpires());
    }

    public function testASignInTokenIsTheAccountsWebActivity(): void
    {
        $user = $this->makeUser();
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())
            ->method('touchLastActive')
            ->with($user, AccountActivityChannel::Web, self::greaterThanOrEqual(time()));

        $this->makeService(self::SECRET_A, users: $users)->generateAccessToken($user);
    }

    public function testASignInFromTheMobileAppIsAppActivity(): void
    {
        $user = $this->makeUser();
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())
            ->method('touchLastActive')
            ->with($user, AccountActivityChannel::App, self::anything());
        $requests = new RequestStack();
        $requests->push(Request::create('/api/v1/auth/login', 'POST', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 Synaplan Mobile V4.2.1']));

        $this->makeService(self::SECRET_A, users: $users, requests: $requests)->generateAccessToken($user);
    }

    public function testARefreshIsTheAccountsActivity(): void
    {
        $user = $this->makeUser();
        $refresh = (new Token())->setUser($user)->setType(TokenService::TYPE_REFRESH)->setToken('refresh-active')->setExpires(time() + 3600)->setUsed(false);
        $tokenRepository = $this->createStub(TokenRepository::class);
        $tokenRepository->method('findValidToken')->willReturn($refresh);
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('touchLastActive')->with($user, AccountActivityChannel::Web, self::anything());

        self::assertNotNull($this->makeService(self::SECRET_A, $tokenRepository, $users)->refreshTokens('refresh-active'));
    }

    public function testAnImpersonationTokenAndADerivedTokenAreNotActivity(): void
    {
        $user = $this->makeUser();
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('touchLastActive');
        $service = $this->makeService(self::SECRET_A, users: $users);

        $service->generateAccessToken($user, impersonatorId: 3);
        $service->generateAccessToken($user, mailboxGeneration: 0);
    }

    #[DataProvider('peopleBehindAnImpersonationToken')]
    public function testAnImpersonationTokenIsWorthNothingWithoutAnActiveAdministratorBehindIt(?bool $isAdmin, bool $isActive, bool $opens): void
    {
        $service = $this->makeService(self::SECRET_A, users: $this->usersWithAdmin($isAdmin, $isActive));

        $payload = $service->validateAccessToken($service->generateAccessToken($this->makeUser(), impersonatorId: 3));

        self::assertSame($opens, null !== $payload);
    }

    /** @return iterable<string, array{?bool, bool, bool}> */
    public static function peopleBehindAnImpersonationToken(): iterable
    {
        yield 'an active administrator' => [true, true, true];
        yield 'demoted meanwhile' => [false, true, false];
        yield 'suspended meanwhile' => [true, false, false];
        yield 'deleted meanwhile' => [null, false, false];
    }

    public function testNoteAccessTokenRecordsTheImpersonatorAndDropsItForANormalToken(): void
    {
        $service = $this->makeService(self::SECRET_A, users: $this->usersWithAdmin(true, true));
        $user = $this->makeUser();
        $request = Request::create('/');

        $impersonated = $service->validateAccessToken(
            $service->generateAccessToken($user, impersonatorId: 3),
        );
        self::assertNotNull($impersonated);
        $service->noteAccessToken($request, $impersonated);
        self::assertSame(7, $request->attributes->get('access_token_user_id'));
        self::assertSame(3, $request->attributes->get(TokenService::IMPERSONATOR_ATTRIBUTE));

        $plain = $service->validateAccessToken($service->generateAccessToken($user));
        self::assertNotNull($plain);
        $service->noteAccessToken($request, $plain);
        self::assertFalse($request->attributes->has(TokenService::IMPERSONATOR_ATTRIBUTE));
    }

    public function testRefreshCookieLifetimeMatchesRefreshTtl(): void
    {
        $before = time();
        $cookie = $this->makeService(self::SECRET_A)->createRefreshCookie('refresh-abc');
        $after = time();

        self::assertSame(TokenService::REFRESH_COOKIE, $cookie->getName());
        self::assertGreaterThanOrEqual($before + TokenService::REFRESH_TOKEN_TTL, $cookie->getExpiresTime());
        self::assertLessThanOrEqual($after + TokenService::REFRESH_TOKEN_TTL, $cookie->getExpiresTime());
    }

    private function usersWithAdmin(?bool $isAdmin, bool $isActive): UserRepository&Stub
    {
        $admin = $this->createStub(User::class);
        $admin->method('isAdmin')->willReturn(true === $isAdmin);
        $admin->method('isActive')->willReturn($isActive);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn(null === $isAdmin ? null : $admin);

        return $users;
    }

    private function makeService(
        string $secret,
        ?TokenRepository $tokenRepository = null,
        ?UserRepository $users = null,
        ?RequestStack $requests = null,
        string $environment = 'prod',
    ): TokenService {
        $users ??= $this->createStub(UserRepository::class);

        return new TokenService(
            $tokenRepository ?? $this->createStub(TokenRepository::class),
            $users,
            new NullLogger(),
            new AuthCookieFactory('test', 'https://synaplan.example.com'),
            new AccountActivityRecorder($users, $requests ?? new RequestStack(), new ClientContextResolver()),
            new PartnerAccountGate(OidcProvidersFixture::none()),
            new LocalTestAccountGate($environment),
            $secret,
        );
    }

    private function makeLocalTestUser(): User&Stub
    {
        return $this->makeUser(localTest: true);
    }

    private function makeUser(string $status = User::ACCOUNT_STATUS_ACTIVE, bool $localTest = false): User&Stub
    {
        $user = $this->createStub(User::class);
        $user->method('getOrigin')->willReturn($localTest ? AccountOrigin::System : AccountOrigin::Signup);
        $user->method('getOriginRef')->willReturn($localTest ? AccountOrigin::REF_LOCAL_TEST : 'email');
        $user->method('getId')->willReturn(7);
        $user->method('getMail')->willReturn('ada@example.com');
        $user->method('getRoles')->willReturn(['ROLE_USER']);
        $user->method('getUserLevel')->willReturn('PRO');
        $user->method('getAccountStatus')->willReturn($status);
        $user->method('getMailboxGeneration')->willReturn(0);
        $open = User::ACCOUNT_STATUS_ACTIVE === $status || User::ACCOUNT_STATUS_PENDING_PAYMENT === $status;
        $user->method('isActive')->willReturn(User::ACCOUNT_STATUS_ACTIVE === $status);
        $user->method('canSignIn')->willReturn($open);

        return $user;
    }
}
