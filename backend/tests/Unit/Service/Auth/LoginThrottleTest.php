<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\EventSubscriber\LoginThrottleSubscriber;
use App\Service\Auth\LoginThrottle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class LoginThrottleTest extends TestCase
{
    private const IP_LIMIT = 5;
    private const ADDRESS_LIMIT = 3;
    private const IP = '203.0.113.7';

    public function testAFreshFormIsOpen(): void
    {
        self::assertNull($this->throttle()->retryAfter('ada@example.com', self::IP));
    }

    public function testWrongPasswordsForOneAddressCloseItForEveryConnection(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i <= self::ADDRESS_LIMIT; ++$i) {
            self::assertNull($throttle->retryAfter('ada@example.com', '198.51.100.'.$i));
            $throttle->failed('ada@example.com', '198.51.100.'.$i);
        }

        $wait = $throttle->retryAfter('Ada@Example.com ', '198.51.100.99');
        self::assertNotNull($wait);
        self::assertGreaterThanOrEqual(1, $wait);
        self::assertLessThanOrEqual(901, $wait);
        self::assertNull($throttle->retryAfter('grace@example.com', '198.51.100.99'), 'another account stays open');
    }

    public function testOneConnectionWalkingManyAddressesIsClosed(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i <= self::IP_LIMIT; ++$i) {
            $throttle->failed('user'.$i.'@example.com', self::IP);
        }

        self::assertNotNull($throttle->retryAfter('fresh@example.com', self::IP));
        self::assertNull($throttle->retryAfter('fresh@example.com', '198.51.100.1'));
    }

    public function testOneIpv6SubscriberSharesOneWindow(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i <= self::IP_LIMIT; ++$i) {
            $throttle->failed('user'.$i.'@example.com', '2001:db8:1:2::'.$i);
        }

        self::assertNotNull($throttle->retryAfter('fresh@example.com', '2001:db8:1:2:ffff::1'));
        self::assertNull($throttle->retryAfter('fresh@example.com', '2001:db8:1:3::1'));
    }

    public function testACorrectPasswordClearsTheAddressButNotTheConnection(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            $throttle->failed('ada@example.com', self::IP);
        }
        $throttle->succeeded('ada@example.com');
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            $throttle->failed('ada@example.com', self::IP);
        }
        self::assertNull($throttle->retryAfter('ada@example.com', self::IP), 'the address window started again');

        $throttle->failed('other@example.com', self::IP);
        self::assertNotNull($throttle->retryAfter('ada@example.com', self::IP), 'the connection window kept every failure');
    }

    public function testNoAddressCountsOnTheConnectionOnly(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i <= self::IP_LIMIT; ++$i) {
            self::assertNull($throttle->retryAfter('', self::IP));
            $throttle->failed('', self::IP);
        }

        self::assertNotNull($throttle->retryAfter('', self::IP));
        self::assertNull($throttle->retryAfter('', '198.51.100.1'), 'no shared window for the empty address');
    }

    public function testTheListenerCountsA401AndThenRefusesBeforeTheController(): void
    {
        $listener = new LoginThrottleSubscriber($this->throttle());

        for ($i = 1; $i <= self::ADDRESS_LIMIT; ++$i) {
            $event = $this->requestEvent('api_auth_login', 'ada@example.com');
            $listener->onRequest($event);
            self::assertNull($event->getResponse());
            $listener->onResponse($this->responseEvent('api_auth_login', 'ada@example.com', Response::HTTP_UNAUTHORIZED));
        }

        $event = $this->requestEvent('api_auth_login', 'ada@example.com');
        $listener->onRequest($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
        self::assertSame(LoginThrottleSubscriber::CODE, json_decode((string) $response->getContent(), true)['code']);
    }

    public function testTheListenerLeavesOtherAnswersAndOtherRoutesAlone(): void
    {
        $listener = new LoginThrottleSubscriber($this->throttle());

        for ($i = 1; $i <= self::IP_LIMIT + 1; ++$i) {
            $listener->onResponse($this->responseEvent('api_auth_login', 'ada@example.com', Response::HTTP_BAD_REQUEST));
            $listener->onResponse($this->responseEvent('api_auth_login', 'ada@example.com', Response::HTTP_FORBIDDEN));
            $listener->onResponse($this->responseEvent('api_auth_me', 'ada@example.com', Response::HTTP_UNAUTHORIZED));
        }

        $event = $this->requestEvent('api_auth_login', 'ada@example.com');
        $listener->onRequest($event);
        self::assertNull($event->getResponse());
    }

    public function testASuccessfulSignInClearsTheAddressThroughTheListener(): void
    {
        $throttle = $this->throttle();
        $listener = new LoginThrottleSubscriber($throttle);
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            $listener->onResponse($this->responseEvent('api_auth_login', 'ada@example.com', Response::HTTP_UNAUTHORIZED));
        }
        $listener->onResponse($this->responseEvent('api_auth_login', 'ada@example.com', Response::HTTP_OK));
        $listener->onResponse($this->responseEvent('api_auth_login', 'ada@example.com', Response::HTTP_UNAUTHORIZED));

        self::assertNull($throttle->retryAfter('ada@example.com', '198.51.100.1'));
    }

    private function throttle(): LoginThrottle
    {
        $storage = new InMemoryStorage();

        return new LoginThrottle(
            new RateLimiterFactory(['id' => 'login_ip', 'policy' => 'sliding_window', 'limit' => self::IP_LIMIT, 'interval' => '15 minutes'], $storage),
            new RateLimiterFactory(['id' => 'login_address', 'policy' => 'sliding_window', 'limit' => self::ADDRESS_LIMIT, 'interval' => '15 minutes'], $storage),
        );
    }

    private function request(string $route, string $email): Request
    {
        $request = Request::create('/api/v1/auth/login', 'POST', server: ['REMOTE_ADDR' => self::IP, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['email' => $email, 'password' => 'not-the-password']));
        $request->attributes->set('_route', $route);

        return $request;
    }

    private function requestEvent(string $route, string $email): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $this->request($route, $email), HttpKernelInterface::MAIN_REQUEST);
    }

    private function responseEvent(string $route, string $email, int $status): ResponseEvent
    {
        return new ResponseEvent($this->createStub(HttpKernelInterface::class), $this->request($route, $email), HttpKernelInterface::MAIN_REQUEST, new JsonResponse([], $status));
    }
}
