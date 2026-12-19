<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Service\Auth\TokenService;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /api/v1/auth/token` hands a signed-in client a short-lived token for
 * an EventSource or a download link. That token signs requests like any
 * access token, but it is not exchanged for another: a session is renewed
 * by its refresh token only.
 */
final class AccessTokenExchangeTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    public function testASessionGetsATokenThatSignsARequest(): void
    {
        $user = $this->user('token-exchange-works@synaplan.internal');
        $exchanged = $this->exchange($user);

        $this->client->request('GET', '/api/v1/auth/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$exchanged]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame($user->getId(), $this->json()['user']['id'] ?? null);
    }

    public function testASessionCanAskAgain(): void
    {
        $user = $this->user('token-exchange-again@synaplan.internal');
        $this->authenticateClient($this->client, $user);

        foreach ([1, 2] as $ignored) {
            $this->client->request('GET', '/api/v1/auth/token');
            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        }
    }

    #[DataProvider('waysToPresentAToken')]
    public function testAnExchangedTokenIsNotExchangedAgain(string $way): void
    {
        $exchanged = $this->exchange($this->user('token-exchange-'.$way.'@synaplan.internal'));

        match ($way) {
            'bearer' => $this->client->request('GET', '/api/v1/auth/token', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$exchanged]),
            'query' => $this->client->request('GET', '/api/v1/auth/token?token='.rawurlencode($exchanged)),
            default => $this->requestWithCookie($exchanged),
        };

        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame('TOKEN_NOT_EXCHANGEABLE', $this->json()['code'] ?? null);
        self::assertArrayNotHasKey('token', $this->json());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysToPresentAToken(): iterable
    {
        yield 'as a Bearer token' => ['bearer'];
        yield 'in the query' => ['query'];
        yield 'as the session cookie' => ['cookie'];
    }

    /**
     * The token the route returns to a signed-in session, with the session
     * itself gone afterwards.
     */
    private function exchange(User $user): string
    {
        $this->authenticateClient($this->client, $user);
        $this->client->request('GET', '/api/v1/auth/token');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $exchanged = $this->json()['token'] ?? null;
        self::assertIsString($exchanged);
        $this->client->getCookieJar()->clear();

        return $exchanged;
    }

    private function requestWithCookie(string $token): void
    {
        $this->client->getCookieJar()->set(new Cookie(TokenService::ACCESS_COOKIE, $token, (string) (time() + TokenService::ACCESS_TOKEN_TTL), '/', 'localhost'));
        $this->client->request('GET', '/api/v1/auth/token');
    }

    private function user(string $mail): User
    {
        $user = (new User())
            ->setMail($mail)
            ->setType('WEB')
            ->setProviderId('local')
            ->setUserLevel('NEW');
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
