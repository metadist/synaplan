<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Service\Auth\TokenService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /api/v1/auth/logout` ends the session on the server.
 *
 * A browser presents its refresh token as a cookie. The native app keeps no
 * cookies: it signs out with its access token as Bearer and its refresh token
 * in the JSON body. Deleting the token from the phone alone left the session
 * open on the server for as long as the token lived.
 */
final class AppSignOutTest extends WebTestCase
{
    private const MOBILE_AGENT = 'Mozilla/5.0 (iPhone) Synaplan Mobile V4.2';
    private const PASSWORD = 'SignOutPass123!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    public function testTheAppsSignOutRevokesTheRefreshTokenInTheBody(): void
    {
        $user = $this->user('app-sign-out@synaplan.internal');
        $refreshToken = $this->tokens()->generateRefreshToken($user);

        $this->signOut($this->tokens()->generateAccessToken($user), json_encode(['refreshToken' => $refreshToken]));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['success' => true, 'message' => 'Logged out'], $this->json());
        self::assertNull($this->tokens()->validateRefreshToken($refreshToken), 'the session the app held is over on the server');
    }

    public function testARevokedTokenRenewsNothing(): void
    {
        $user = $this->user('app-sign-out-renew@synaplan.internal');
        $refreshToken = $this->tokens()->generateRefreshToken($user);
        $this->signOut($this->tokens()->generateAccessToken($user), json_encode(['refreshToken' => $refreshToken]));

        $this->refresh($refreshToken);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
        self::assertSame('INVALID_REFRESH_TOKEN', $this->json()['code'] ?? null);
    }

    public function testAnotherSessionOfTheAccountStaysOpen(): void
    {
        $user = $this->user('app-sign-out-two-devices@synaplan.internal');
        $phone = $this->tokens()->generateRefreshToken($user);
        $laptop = $this->tokens()->generateRefreshToken($user);

        $this->signOut($this->tokens()->generateAccessToken($user), json_encode(['refreshToken' => $phone]));

        self::assertNull($this->tokens()->validateRefreshToken($phone));
        self::assertNotNull($this->tokens()->validateRefreshToken($laptop), 'a sign-out ends one session, not every device');
    }

    /**
     * An access token lives five minutes. The app that signs out later than
     * that is refused once, renews the access token and asks again.
     */
    public function testTheAppFinishesItsSignOutAfterTheAccessTokenExpired(): void
    {
        $user = $this->user('app-sign-out-idle@synaplan.internal');
        $refreshToken = $this->tokens()->generateRefreshToken($user);
        $body = json_encode(['refreshToken' => $refreshToken]);

        $this->signOut($this->tokens()->generateAccessToken($user).'-no-longer-valid', $body);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
        self::assertSame('AUTH_FAILED', $this->json()['code'] ?? null);
        self::assertNotNull($this->tokens()->validateRefreshToken($refreshToken), 'a refused sign-out revokes nothing');

        $this->refresh($refreshToken);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $renewed = $this->json()['tokens']['accessToken'] ?? null;
        self::assertIsString($renewed);

        $this->signOut($renewed, $body);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->tokens()->validateRefreshToken($refreshToken));
    }

    /**
     * The answer does not say whether a token was known.
     */
    #[DataProvider('bodiesThatRevokeNothing')]
    public function testASignOutThatRevokesNothingAnswersTheSame(?string $body, string $contentType): void
    {
        $user = $this->user('app-sign-out-nothing-'.md5($contentType.$body).'@synaplan.internal');
        $kept = $this->tokens()->generateRefreshToken($user);
        if (null !== $body) {
            $body = str_replace('<the-session>', $kept, $body);
        }

        $this->signOut($this->tokens()->generateAccessToken($user), $body, $contentType);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['success' => true, 'message' => 'Logged out'], $this->json());
        self::assertNotNull($this->tokens()->validateRefreshToken($kept));
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function bodiesThatRevokeNothing(): iterable
    {
        yield 'no body, as a browser sends' => [null, 'application/json'];
        yield 'a token the server never issued' => ['{"refreshToken":"not-a-token-of-this-server"}', 'application/json'];
        yield 'a token that is not text' => ['{"refreshToken":["<the-session>"]}', 'application/json'];
        yield 'an empty token' => ['{"refreshToken":""}', 'application/json'];
        yield 'a body that is not JSON' => ['refreshToken', 'application/json'];
        // Only JSON is read, so a cross-site form cannot name a token.
        yield 'a form field' => ['refreshToken=<the-session>', 'application/x-www-form-urlencoded'];
    }

    public function testATokenThatWasRevokedBeforeAnswersTheSame(): void
    {
        $user = $this->user('app-sign-out-twice@synaplan.internal');
        $refreshToken = $this->tokens()->generateRefreshToken($user);
        $body = json_encode(['refreshToken' => $refreshToken]);
        $this->signOut($this->tokens()->generateAccessToken($user), $body);

        $this->signOut($this->tokens()->generateAccessToken($user), $body);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['success' => true, 'message' => 'Logged out'], $this->json());
    }

    public function testNobodyRevokesATokenWithoutSigningIn(): void
    {
        $user = $this->user('app-sign-out-anonymous@synaplan.internal');
        $refreshToken = $this->tokens()->generateRefreshToken($user);

        $this->client->request(
            'POST',
            '/api/v1/auth/logout',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => self::MOBILE_AGENT],
            content: json_encode(['refreshToken' => $refreshToken]),
        );

        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
        self::assertNotNull($this->tokens()->validateRefreshToken($refreshToken));
    }

    public function testABrowsersSignOutRevokesTheCookieTokenAndClearsTheCookies(): void
    {
        $this->user('browser-sign-out@synaplan.internal');
        $this->client->request(
            'POST',
            '/api/v1/auth/login',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => 'browser-sign-out@synaplan.internal', 'password' => self::PASSWORD]),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $refreshToken = $this->client->getCookieJar()->get(TokenService::REFRESH_COOKIE)?->getValue();
        self::assertIsString($refreshToken);

        $this->client->request('POST', '/api/v1/auth/logout');

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['success' => true, 'message' => 'Logged out'], $this->json());
        self::assertNull($this->tokens()->validateRefreshToken($refreshToken));
        self::assertNull($this->client->getCookieJar()->get(TokenService::REFRESH_COOKIE));
        self::assertNull($this->client->getCookieJar()->get(TokenService::ACCESS_COOKIE));
    }

    /**
     * The app's request: no cookies, the access token as Bearer.
     */
    private function signOut(string $accessToken, ?string $body, string $contentType = 'application/json'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(
            'POST',
            '/api/v1/auth/logout',
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$accessToken,
                'CONTENT_TYPE' => $contentType,
                'HTTP_USER_AGENT' => self::MOBILE_AGENT,
            ],
            content: $body,
        );
    }

    private function refresh(string $refreshToken): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(
            'POST',
            '/api/v1/auth/refresh',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => self::MOBILE_AGENT],
            content: json_encode(['refreshToken' => $refreshToken]),
        );
    }

    private function tokens(): TokenService
    {
        return static::getContainer()->get(TokenService::class);
    }

    private function user(string $mail): User
    {
        $user = (new User())
            ->setMail($mail)
            ->setType('WEB')
            ->setProviderId('local')
            ->setUserLevel('NEW');
        $user->setPw(password_hash(self::PASSWORD, PASSWORD_BCRYPT));
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
