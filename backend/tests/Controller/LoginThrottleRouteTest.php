<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\EventSubscriber\LoginThrottleSubscriber;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The sign-in route really runs behind the wrong-password windows. The
 * windows themselves are covered in LoginThrottleTest; the suite's limits are
 * wide open (phpunit.xml.dist), so these tests read and fill a window directly.
 */
final class LoginThrottleRouteTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testAWrongPasswordCountsInTheAddressWindow(): void
    {
        $email = 'throttle-count-'.bin2hex(random_bytes(6)).'@example.com';
        $before = $this->addressWindow($email)->consume(0)->getRemainingTokens();

        $this->signIn($email);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        self::assertSame($before - 1, $this->addressWindow($email)->consume(0)->getRemainingTokens());
    }

    public function testAFullAddressWindowAnswers429BeforeThePasswordCheck(): void
    {
        $email = 'throttle-full-'.bin2hex(random_bytes(6)).'@example.com';
        $window = $this->addressWindow($email);
        $window->consume($window->consume(0)->getRemainingTokens());

        $this->signIn(strtoupper($email));

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        $response = $this->client->getResponse();
        self::assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
        self::assertSame(LoginThrottleSubscriber::CODE, json_decode((string) $response->getContent(), true)['code']);
    }

    public function testASpellingTheDatabaseTreatsAsTheSameAddressSharesItsWindow(): void
    {
        $email = 'throttle-fold-'.bin2hex(random_bytes(6)).'@example.com';
        $before = $this->addressWindow($email)->consume(0)->getRemainingTokens();

        $this->signIn(str_replace('throttle', 'THRÓTTLE', $email));
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        self::assertSame($before - 1, $this->addressWindow($email)->consume(0)->getRemainingTokens());
    }

    public function testA401FromTheFirewallIsNotCounted(): void
    {
        $email = 'throttle-firewall-'.bin2hex(random_bytes(6)).'@example.com';
        $before = $this->addressWindow($email)->consume(0)->getRemainingTokens();

        $this->signIn($email, ['HTTP_X_API_KEY' => 'sk_not_a_real_key']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        self::assertSame($before, $this->addressWindow($email)->consume(0)->getRemainingTokens());
    }

    public function testAnAddressThatIsNotTextNeverReachesThePasswordCheck(): void
    {
        $this->client->request('POST', '/api/v1/auth/login', [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'email' => ['someone@example.com', 'other@example.com'],
            'password' => 'not-the-password',
        ]));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    /**
     * @param array<string, string> $server
     */
    private function signIn(string $email, array $server = []): void
    {
        $this->client->request('POST', '/api/v1/auth/login', [], [], ['CONTENT_TYPE' => 'application/json'] + $server, (string) json_encode([
            'email' => $email,
            'password' => 'not-the-password',
        ]));
    }

    private function addressWindow(string $email): LimiterInterface
    {
        $factory = static::getContainer()->get('limiter.login_address');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);

        $key = static::getContainer()->get(UserRepository::class)->mailCollationKey($email);
        self::assertNotNull($key);

        return $factory->create(hash('sha256', $key));
    }
}
