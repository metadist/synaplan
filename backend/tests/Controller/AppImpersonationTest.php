<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Token;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Auth\TokenService;
use App\Service\Iam\IamConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "View as user" in the mobile app, which has no cookies: the access token
 * travels as a Bearer header and the refresh token in the JSON body. The
 * cookie jar is emptied before every request, as the app never sends one.
 */
final class AppImpersonationTest extends WebTestCase
{
    private const APP = 'Mozilla/5.0 (iPhone) Synaplan Mobile V4.0';
    private const PASSWORD = 'AdminPass123!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;
    private User $target;
    private string $access;
    private string $refresh;
    private ?string $storeProduct = null;

    protected function setUp(): void
    {
        // The purchase route answers 404 while no store product is mapped.
        $this->storeProduct = $_ENV['IAP_PRODUCT_PRO'] ?? null;
        $_ENV['IAP_PRODUCT_PRO'] = $_SERVER['IAP_PRODUCT_PRO'] = 'com.example.pro';
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->admin = $this->createUser('app-view-as-admin@example.com', 'ADMIN');
        $this->target = $this->createUser('app-view-as-target@example.com', 'PRO');
        [$this->access, $this->refresh] = $this->signIn($this->admin);
    }

    protected function tearDown(): void
    {
        unset($_ENV['IAP_PRODUCT_PRO'], $_SERVER['IAP_PRODUCT_PRO']);
        if (null !== $this->storeProduct) {
            $_ENV['IAP_PRODUCT_PRO'] = $_SERVER['IAP_PRODUCT_PRO'] = $this->storeProduct;
        }
        $this->em->clear();
        static::getContainer()->get(ConfigRepository::class)->deleteValue($this->admin->getId(), IamConfig::CONFIG_GROUP, IamConfig::KEY_ADMIN_IMPERSONATION);
        foreach (['app-view-as-admin@example.com', 'app-view-as-target@example.com', 'app-view-as-peer@example.com'] as $mail) {
            $user = $this->em->getRepository(User::class)->findOneBy(['mail' => $mail]);
            if (null === $user) {
                continue;
            }
            foreach ($this->em->getRepository(Token::class)->findBy(['user' => $user]) as $token) {
                $this->em->remove($token);
            }
            $this->em->flush();
            $this->em->remove($user);
            $this->em->flush();
        }
        parent::tearDown();
    }

    public function testStartGivesTheAppOneAccessTokenAndNoRefreshToken(): void
    {
        $answer = $this->start();

        self::assertSame(['accessToken', 'tokenType', 'expiresIn'], array_keys($answer['tokens']));
        self::assertSame([], $this->client->getResponse()->headers->getCookies(), 'the app gets no cookie');
        self::assertSame([], $this->refreshTokensOf($this->target), 'no refresh token exists for the target');

        $me = $this->call('GET', '/api/v1/auth/me', $answer['tokens']['accessToken']);
        self::assertSame($this->target->getId(), $me['user']['id']);
        self::assertSame($this->admin->getId(), $me['impersonator']['id']);
    }

    public function testStartWithoutTheRefreshTokenIsRefused(): void
    {
        $this->call('POST', $this->startPath(), $this->access, []);

        self::assertResponseStatusCodeSame(403);
    }

    public function testStartWithSomebodyElsesRefreshTokenIsRefused(): void
    {
        $peer = $this->createUser('app-view-as-peer@example.com', 'ADMIN');
        [, $foreign] = $this->signIn($peer);

        foreach ([$foreign, 'unknown-token'] as $token) {
            $answer = $this->call('POST', $this->startPath(), $this->access, ['refreshToken' => $token]);
            self::assertResponseStatusCodeSame(403);
            self::assertArrayNotHasKey('tokens', $answer);
        }
    }

    public function testImpersonationsAreNotNested(): void
    {
        $peer = $this->createUser('app-view-as-peer@example.com', 'ADMIN');
        $asPeer = $this->start($peer)['tokens']['accessToken'];

        $answer = $this->call('POST', $this->startPath(), $asPeer, ['refreshToken' => $this->refresh]);

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('Already impersonating', $answer['error']);
    }

    public function testRefreshStaysOnTheViewedAccountAndKeepsTheMarker(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];

        $answer = $this->call('POST', '/api/v1/auth/refresh', null, ['refreshToken' => $this->refresh, 'accessToken' => $viewing]);

        self::assertResponseIsSuccessful();
        self::assertSame($this->target->getId(), $answer['user']['id']);
        self::assertArrayNotHasKey('refreshToken', $answer['tokens']);
        self::assertSame($this->admin->getId(), $answer['impersonator']['id'], 'the app keeps its banner and its purchase lock');
        $me = $this->call('GET', '/api/v1/auth/me', $answer['tokens']['accessToken']);
        self::assertSame($this->admin->getId(), $me['impersonator']['id']);
    }

    public function testRefreshWithTheAdminsOwnOrAnUnreadableAccessTokenRenewsTheAdmin(): void
    {
        foreach ([$this->access, 'not-a-token', null] as $old) {
            $answer = $this->call('POST', '/api/v1/auth/refresh', null, ['refreshToken' => $this->refresh, 'accessToken' => $old]);
            self::assertResponseIsSuccessful();
            self::assertSame($this->admin->getId(), $answer['user']['id']);
            self::assertSame($this->refresh, $answer['tokens']['refreshToken']);
        }
    }

    public function testAnImpersonationTokenIsNotRenewedWithAnotherAccountsRefreshToken(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];
        $peer = $this->createUser('app-view-as-peer@example.com', 'ADMIN');
        foreach ([$this->signIn($peer)[1], $this->signIn($this->target)[1]] as $foreign) {
            $answer = $this->call('POST', '/api/v1/auth/refresh', null, ['refreshToken' => $foreign, 'accessToken' => $viewing]);
            self::assertResponseStatusCodeSame(401);
            self::assertSame('IMPERSONATION_EXPIRED', $answer['code']);
        }
    }

    public function testRefreshEndsWhenTheAdminLostTheRole(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];
        $this->demoteAdmin();

        $answer = $this->call('POST', '/api/v1/auth/refresh', null, ['refreshToken' => $this->refresh, 'accessToken' => $viewing]);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('IMPERSONATION_EXPIRED', $answer['code']);

        $this->call('POST', '/api/v1/admin/impersonate/exit', $viewing, ['refreshToken' => $this->refresh]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheViewEndsAtOnceForSomebodyWhoIsNoAdministratorAnyMore(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];
        $forUrls = $this->call('GET', '/api/v1/auth/token', $viewing)['token'];
        $this->setAccountStatusOf($this->admin, User::ACCOUNT_STATUS_SUSPENDED);
        $this->assertOpensNothing($viewing, $forUrls);

        $this->setAccountStatusOf($this->admin, User::ACCOUNT_STATUS_ACTIVE);
        $this->call('GET', '/api/v1/auth/me', $viewing);
        self::assertResponseIsSuccessful();

        $this->demoteAdmin();
        $this->assertOpensNothing($viewing, $forUrls);
    }

    public function testTurningTheSettingOffEndsARunningView(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];
        $this->turnImpersonationOff();

        $answer = $this->call('POST', '/api/v1/auth/refresh', null, ['refreshToken' => $this->refresh, 'accessToken' => $viewing]);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('IMPERSONATION_EXPIRED', $answer['code']);

        $this->call('POST', '/api/v1/admin/impersonate/exit', $viewing, ['refreshToken' => $this->refresh]);
        self::assertResponseIsSuccessful();
    }

    public function testExitRestoresTheAdmin(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];

        $answer = $this->call('POST', '/api/v1/admin/impersonate/exit', $viewing, ['refreshToken' => $this->refresh]);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        $me = $this->call('GET', '/api/v1/auth/me', $answer['tokens']['accessToken']);
        self::assertSame($this->admin->getId(), $me['user']['id']);
        self::assertNull($me['impersonator']);
        self::assertNotNull(static::getContainer()->get(TokenService::class)->validateRefreshToken($this->refresh));
    }

    public function testExitNeedsAnImpersonationAndItsAdmin(): void
    {
        $this->call('POST', '/api/v1/admin/impersonate/exit', $this->access, ['refreshToken' => $this->refresh]);
        self::assertResponseStatusCodeSame(403);

        $viewing = $this->start()['tokens']['accessToken'];
        $peer = $this->createUser('app-view-as-peer@example.com', 'ADMIN');
        foreach ([$this->signIn($peer)[1], null] as $token) {
            $this->call('POST', '/api/v1/admin/impersonate/exit', $viewing, ['refreshToken' => $token]);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testATokenForAStreamKeepsTheMarker(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];

        $token = $this->call('GET', '/api/v1/auth/token', $viewing)['token'];

        $claims = static::getContainer()->get(TokenService::class)->validateAccessToken($token);
        self::assertSame($this->admin->getId(), $claims['impersonator_id'] ?? null);
        // Such a token ends up in URLs: it does not name the administrator.
        self::assertNull($this->call('GET', '/api/v1/auth/me', $token)['impersonator']);
    }

    public function testSignOutEndsTheAdminsSession(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];

        $this->call('POST', '/api/v1/auth/logout', $viewing, ['refreshToken' => $this->refresh]);

        self::assertResponseIsSuccessful();
        self::assertNull(static::getContainer()->get(TokenService::class)->validateRefreshToken($this->refresh));
    }

    public function testRevokeAllEndsTheAdminsSessionsAndNotTheTargets(): void
    {
        [, $targetRefresh] = $this->signIn($this->target);
        $viewing = $this->start()['tokens']['accessToken'];

        $this->call('POST', '/api/v1/auth/revoke-all', $viewing);

        self::assertResponseIsSuccessful();
        $tokens = static::getContainer()->get(TokenService::class);
        self::assertNull($tokens->validateRefreshToken($this->refresh));
        self::assertNotNull($tokens->validateRefreshToken($targetRefresh));
    }

    public function testRevokeAllOfADemotedAdminDoesNotFallBackToTheTarget(): void
    {
        [, $targetRefresh] = $this->signIn($this->target);
        $viewing = $this->start()['tokens']['accessToken'];
        $this->demoteAdmin();

        $this->call('POST', '/api/v1/auth/revoke-all', $viewing);

        self::assertResponseStatusCodeSame(401);
        self::assertNotNull(static::getContainer()->get(TokenService::class)->validateRefreshToken($targetRefresh));
    }

    public function testRevokeAllWithATokenMadeForUrlsDoesNotFallBackToTheTarget(): void
    {
        [, $targetRefresh] = $this->signIn($this->target);
        $forUrls = $this->call('GET', '/api/v1/auth/token', $this->start()['tokens']['accessToken'])['token'];

        $this->call('POST', '/api/v1/auth/revoke-all', $forUrls);

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull(static::getContainer()->get(TokenService::class)->validateRefreshToken($targetRefresh));
    }

    public function testAStorePurchaseIsNotBookedToTheViewedAccount(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];

        $answer = $this->call('POST', '/api/v1/iap/verify', $viewing, ['platform' => 'apple', 'receipt' => 'any']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('IMPERSONATION', $answer['code']);
    }

    public function testOnlyAnAdministratorStarts(): void
    {
        [$access, $refresh] = $this->signIn($this->target);

        $answer = $this->call('POST', $this->startPath($this->admin), $access, ['refreshToken' => $refresh]);

        self::assertResponseStatusCodeSame(403);
        self::assertArrayNotHasKey('tokens', $answer);
        $this->call('POST', $this->startPath(), null, ['refreshToken' => $this->refresh]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheOwnAccountIsRefused(): void
    {
        $answer = $this->call('POST', $this->startPath($this->admin), $this->access, ['refreshToken' => $this->refresh]);

        self::assertResponseStatusCodeSame(403);
        self::assertArrayNotHasKey('tokens', $answer);
    }

    public function testAClosedAccountIsRefusedAndOneThatWaitsForPaymentIsNot(): void
    {
        foreach ([User::ACCOUNT_STATUS_SUSPENDED, User::ACCOUNT_STATUS_BANNED] as $status) {
            $this->setAccountStatusOf($this->target, $status);
            $answer = $this->call('POST', $this->startPath(), $this->access, ['refreshToken' => $this->refresh]);
            self::assertResponseStatusCodeSame(403, $status);
            self::assertArrayNotHasKey('tokens', $answer);
        }

        $this->setAccountStatusOf($this->target, User::ACCOUNT_STATUS_PENDING_PAYMENT);
        self::assertArrayHasKey('accessToken', $this->start()['tokens']);
    }

    public function testStartIsRefusedWhileTheSettingIsOff(): void
    {
        $this->turnImpersonationOff();

        $answer = $this->call('POST', $this->startPath(), $this->access, ['refreshToken' => $this->refresh]);

        self::assertResponseStatusCodeSame(403);
        self::assertArrayNotHasKey('tokens', $answer);
    }

    public function testAnExpiredAccessTokenIsRenewedAndThenEndsTheView(): void
    {
        $expired = $this->expired($this->start()['tokens']['accessToken']);
        $this->call('POST', '/api/v1/admin/impersonate/exit', $expired, ['refreshToken' => $this->refresh]);
        self::assertResponseStatusCodeSame(401);

        $answer = $this->call('POST', '/api/v1/auth/refresh', null, ['refreshToken' => $this->refresh, 'accessToken' => $expired]);
        self::assertResponseIsSuccessful();
        self::assertSame($this->target->getId(), $answer['user']['id']);

        $this->call('POST', '/api/v1/admin/impersonate/exit', $answer['tokens']['accessToken'], ['refreshToken' => $this->refresh]);
        self::assertResponseIsSuccessful();
    }

    public function testAForgedMarkerDoesNotOpenTheTarget(): void
    {
        [$json, $signature] = explode('.', $this->access);
        $claims = (array) json_decode((string) base64_decode($json, true), true);
        $forged = base64_encode((string) json_encode(['user_id' => $this->target->getId(), 'impersonator_id' => $this->admin->getId()] + $claims)).'.'.$signature;

        $answer = $this->call('POST', '/api/v1/auth/refresh', null, ['refreshToken' => $this->refresh, 'accessToken' => $forged]);

        self::assertSame($this->admin->getId(), $answer['user']['id']);
    }

    public function testRefreshEndsWhenTheTargetIsSuspendedAndTheAdminComesBack(): void
    {
        $viewing = $this->start()['tokens']['accessToken'];
        $this->setAccountStatusOf($this->target, User::ACCOUNT_STATUS_SUSPENDED);

        $answer = $this->call('POST', '/api/v1/auth/refresh', null, ['refreshToken' => $this->refresh, 'accessToken' => $viewing]);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('IMPERSONATION_EXPIRED', $answer['code']);

        $answer = $this->call('POST', '/api/v1/auth/refresh', null, ['refreshToken' => $this->refresh]);
        self::assertSame($this->admin->getId(), $answer['user']['id']);
    }

    private function startPath(?User $target = null): string
    {
        return '/api/v1/admin/impersonate/'.($target ?? $this->target)->getId();
    }

    /** @return array<string, mixed> */
    private function start(?User $target = null): array
    {
        $answer = $this->call('POST', $this->startPath($target), $this->access, ['refreshToken' => $this->refresh]);
        self::assertResponseIsSuccessful();

        return $answer;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?string $bearer, ?array $body = null): array
    {
        $this->client->getCookieJar()->clear();
        $server = ['HTTP_USER_AGENT' => self::APP, 'CONTENT_TYPE' => 'application/json'];
        if (null !== $bearer) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$bearer;
        }
        $this->client->request($method, $path, [], [], $server, null === $body ? null : (string) json_encode($body));

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @return array{string, string} access and refresh token */
    private function signIn(User $user): array
    {
        $tokens = $this->call('POST', '/api/v1/auth/login', null, ['email' => $user->getMail(), 'password' => self::PASSWORD])['tokens'];

        return [$tokens['accessToken'], $tokens['refreshToken']];
    }

    private function turnImpersonationOff(): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue($this->admin->getId(), IamConfig::CONFIG_GROUP, IamConfig::KEY_ADMIN_IMPERSONATION, IamConfig::IMPERSONATION_DISABLED);
    }

    private function assertOpensNothing(string $viewing, string $forUrls): void
    {
        $this->call('GET', '/api/v1/auth/me', $viewing);
        self::assertResponseStatusCodeSame(401);
        $this->call('GET', '/api/v1/chats?token='.urlencode($forUrls), null);
        self::assertResponseStatusCodeSame(401);
    }

    private function demoteAdmin(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $admin = $em->getRepository(User::class)->find($this->admin->getId());
        self::assertNotNull($admin);
        $admin->setUserLevel('PRO');
        $em->flush();
    }

    private function setAccountStatusOf(User $user, string $status): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $account = $em->getRepository(User::class)->find($user->getId());
        self::assertNotNull($account);
        $account->setAccountStatus($status);
        $em->flush();
    }

    /** The same token, signed again with an expiry in the past. */
    private function expired(string $token): string
    {
        $claims = (array) json_decode((string) base64_decode(explode('.', $token)[0], true), true);

        return (new \ReflectionMethod(TokenService::class, 'encodeToken'))
            ->invoke(static::getContainer()->get(TokenService::class), ['exp' => time() - 60] + $claims);
    }

    /** @return list<Token> */
    private function refreshTokensOf(User $user): array
    {
        return static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Token::class)->findBy(['user' => $user->getId()]);
    }

    private function createUser(string $email, string $level): User
    {
        $user = new User();
        $user->setMail($email);
        $user->setPw(password_hash(self::PASSWORD, PASSWORD_BCRYPT));
        $user->setUserLevel($level);
        $user->setProviderId('local');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $user->setUserDetails([]);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
