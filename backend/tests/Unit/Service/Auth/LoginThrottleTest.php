<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\EventSubscriber\LoginThrottleSubscriber;
use App\Repository\UserRepository;
use App\Service\Auth\LoginAttempt;
use App\Service\Auth\LoginRateLimited;
use App\Service\Auth\LoginThrottle;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class LoginThrottleTest extends TestCase
{
    private const IP_LIMIT = 5;
    private const ADDRESS_LIMIT = 3;
    private const IP = '203.0.113.7';

    private LockFactory $locks;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->locks = new LockFactory(new InMemoryStore());
        $this->clock = new MockClock();
    }

    public function testAFreshFormIsOpen(): void
    {
        $throttle = $this->throttle();

        self::assertNull($this->refusal($throttle, 'ada@example.com', self::IP));
    }

    public function testWrongPasswordsForOneAddressCloseItForEveryConnection(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i <= self::ADDRESS_LIMIT; ++$i) {
            $this->wrongPassword($throttle, 'ada@example.com', '198.51.100.'.$i);
        }

        $wait = $this->refusal($throttle, 'Ada@Example.com ', '198.51.100.99');
        self::assertNotNull($wait);
        self::assertGreaterThanOrEqual(1, $wait);
        self::assertLessThanOrEqual(901, $wait);
        self::assertNull($this->refusal($throttle, 'grace@example.com', '198.51.100.99'), 'another account stays open');
    }

    public function testSpellingsTheDatabaseTreatsAsOneAccountShareOneWindow(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('mailCollationKey')->willReturnCallback(
            static fn (string $email): string => bin2hex(strtr(mb_strtolower($email), ['á' => 'a']))
        );
        $throttle = $this->throttle($users);

        $this->wrongPassword($throttle, 'ada@example.com', '198.51.100.1');
        $this->wrongPassword($throttle, 'áda@example.com', '198.51.100.2');
        $this->wrongPassword($throttle, 'ÁDA@EXAMPLE.COM', '198.51.100.3');

        self::assertNotNull($this->refusal($throttle, 'Ada@example.com', '198.51.100.4'));
        self::assertNull($this->refusal($throttle, 'adb@example.com', '198.51.100.4'));
    }

    public function testOneConnectionWalkingManyAddressesIsClosed(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i <= self::IP_LIMIT; ++$i) {
            $this->wrongPassword($throttle, 'user'.$i.'@example.com', self::IP);
        }

        self::assertNotNull($this->refusal($throttle, 'fresh@example.com', self::IP));
        self::assertNull($this->refusal($throttle, 'fresh@example.com', '198.51.100.1'));
    }

    public function testOneIpv6SubscriberSharesOneWindow(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i <= self::IP_LIMIT; ++$i) {
            $this->wrongPassword($throttle, 'user'.$i.'@example.com', '2001:db8:1:2::'.$i);
        }

        self::assertNotNull($this->refusal($throttle, 'fresh@example.com', '2001:db8:1:2:ffff::1'));
        self::assertNull($this->refusal($throttle, 'fresh@example.com', '2001:db8:1:3::1'));
    }

    public function testACorrectPasswordClearsTheAddressButNotTheConnection(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            $this->wrongPassword($throttle, 'ada@example.com', self::IP);
        }
        $throttle->finish($throttle->begin('ada@example.com', self::IP), true);
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            $this->wrongPassword($throttle, 'ada@example.com', self::IP);
        }
        self::assertNull($this->refusal($throttle, 'ada@example.com', self::IP), 'the address window started again');

        $this->wrongPassword($throttle, 'other@example.com', self::IP);
        self::assertNotNull($this->refusal($throttle, 'ada@example.com', self::IP), 'the connection window kept every failure');
    }

    public function testAnAttemptWithoutAPasswordVerdictCountsForNothing(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i <= self::IP_LIMIT + 1; ++$i) {
            $throttle->finish($throttle->begin('ada@example.com', self::IP), null);
        }

        self::assertNull($this->refusal($throttle, 'ada@example.com', self::IP));
    }

    public function testParallelAttemptsCannotShareTheLastPlaceOfAWindow(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            $this->wrongPassword($throttle, 'ada@example.com', '198.51.100.'.$i);
        }

        // One place is left and an open attempt holds it.
        $open = $throttle->begin('ada@example.com', '198.51.100.50');
        self::assertSame(1, $this->refusal($throttle, 'ada@example.com', '198.51.100.51'));

        $throttle->finish($open, false);
        self::assertGreaterThan(1, $this->refusal($throttle, 'ada@example.com', '198.51.100.51'), 'the window is now full');
    }

    public function testAnOpenAttemptThatEndsWithoutAVerdictGivesItsPlaceBack(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            $this->wrongPassword($throttle, 'ada@example.com', '198.51.100.'.$i);
        }

        $throttle->finish($throttle->begin('ada@example.com', '198.51.100.50'), null);

        self::assertNull($this->refusal($throttle, 'ada@example.com', '198.51.100.51'));
    }

    public function testAnAbandonedAttemptFreesItsPlaceAtItsOwnTimeWhileOthersKeepComing(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            $this->wrongPassword($throttle, 'ada@example.com', '198.51.100.'.$i);
        }

        // The attempt on the last place never reports back.
        $throttle->begin('ada@example.com', '198.51.100.50');
        for ($second = 1; $second <= 29; ++$second) {
            $this->clock->sleep(1);
            self::assertSame(1, $this->refusal($throttle, 'ada@example.com', '198.51.100.51'), 'still held after '.$second.' s of other traffic');
        }

        $this->clock->sleep(2);
        self::assertNull($this->refusal($throttle, 'ada@example.com', '198.51.100.51'));
    }

    public function testACounterThatCannotBeWrittenDoesNotReplaceTheAnswer(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('mailCollationKey')->willReturn(null);
        $failing = $this->createStub(RateLimiterFactoryInterface::class);
        $failing->method('create')->willThrowException(new \RuntimeException('store is down'));
        $listener = new LoginThrottleSubscriber(new LoginThrottle($failing, $failing, $this->locks, new ArrayAdapter(), $users, $this->clock), new NullLogger());

        $request = $this->request('api_auth_login', ['email' => 'ada@example.com', 'password' => 'p']);
        $request->attributes->set('_login_attempt', new LoginAttempt('203.0.113.7', null, 'a1'));
        $event = $this->responseEvent($request, Response::HTTP_UNAUTHORIZED);
        $listener->onResponse($event);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $event->getResponse()->getStatusCode());
    }

    public function testAnAttemptIdIsNeverANumber(): void
    {
        $throttle = $this->throttle();

        // An id of digits only would become an integer array key in the
        // stored list of open attempts and would hold no place.
        for ($i = 1; $i <= 200; ++$i) {
            $attempt = $throttle->begin('user'.$i.'@example.com', '198.51.100.'.($i % 250));
            self::assertMatchesRegularExpression('/^a[0-9a-f]{16}$/', $attempt->id);
            $throttle->finish($attempt, null);
        }
    }

    public function testAttemptsRunSideBySideWhileThereIsRoom(): void
    {
        $throttle = $this->throttle();

        $first = $throttle->begin('ada@example.com', self::IP);
        $second = $throttle->begin('ada@example.com', self::IP);
        $throttle->finish($first, true);
        $throttle->finish($second, true);

        self::assertNull($this->refusal($throttle, 'ada@example.com', self::IP));
    }

    public function testNoAddressCountsOnTheConnectionOnly(): void
    {
        $throttle = $this->throttle();
        for ($i = 1; $i <= self::IP_LIMIT; ++$i) {
            $this->wrongPassword($throttle, '', self::IP);
        }

        self::assertNotNull($this->refusal($throttle, '', self::IP));
        self::assertNull($this->refusal($throttle, '', '198.51.100.1'), 'no shared window for the empty address');
    }

    public function testTheListenerCountsThe401OfAnAttemptItLetThroughAndThenRefuses(): void
    {
        $listener = new LoginThrottleSubscriber($this->throttle(), new NullLogger());

        for ($i = 1; $i <= self::ADDRESS_LIMIT; ++$i) {
            self::assertNull($this->answer($listener, Response::HTTP_UNAUTHORIZED));
        }

        $response = $this->answer($listener, Response::HTTP_UNAUTHORIZED);
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
        self::assertSame(LoginThrottleSubscriber::CODE, json_decode((string) $response->getContent(), true)['code']);
    }

    public function testA401FromBeforeTheControllerIsNotCounted(): void
    {
        $listener = new LoginThrottleSubscriber($this->throttle(), new NullLogger());

        // The firewall answered: onRequest never ran for these requests.
        for ($i = 1; $i <= self::IP_LIMIT + 1; ++$i) {
            $listener->onResponse($this->responseEvent($this->request('api_auth_login', ['email' => 'ada@example.com']), Response::HTTP_UNAUTHORIZED));
        }

        self::assertNull($this->answer($listener, Response::HTTP_OK));
    }

    public function testOtherAnswersAndOtherRoutesAreNotCounted(): void
    {
        $listener = new LoginThrottleSubscriber($this->throttle(), new NullLogger());

        for ($i = 1; $i <= self::IP_LIMIT + 1; ++$i) {
            self::assertNull($this->answer($listener, Response::HTTP_BAD_REQUEST));
            self::assertNull($this->answer($listener, Response::HTTP_FORBIDDEN));
            self::assertNull($this->answer($listener, Response::HTTP_UNAUTHORIZED, 'api_auth_me'));
        }
    }

    public function testAnAddressThatIsNotTextIsRefusedBeforeTheController(): void
    {
        $listener = new LoginThrottleSubscriber($this->throttle(), new NullLogger());
        $event = $this->requestEvent($this->request('api_auth_login', ['email' => ['ada@example.com', 'x'], 'password' => 'p']));

        $listener->onRequest($event);

        self::assertSame(Response::HTTP_BAD_REQUEST, $event->getResponse()?->getStatusCode());
    }

    public function testASuccessfulSignInClearsTheAddressThroughTheListener(): void
    {
        $listener = new LoginThrottleSubscriber($this->throttle(), new NullLogger());
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            self::assertNull($this->answer($listener, Response::HTTP_UNAUTHORIZED));
        }
        self::assertNull($this->answer($listener, Response::HTTP_OK));
        for ($i = 1; $i < self::ADDRESS_LIMIT; ++$i) {
            self::assertNull($this->answer($listener, Response::HTTP_UNAUTHORIZED));
        }

        self::assertNull($this->answer($listener, Response::HTTP_OK));
    }

    private function throttle(?UserRepository $users = null): LoginThrottle
    {
        $storage = new InMemoryStorage();
        if (null === $users) {
            $users = $this->createStub(UserRepository::class);
            $users->method('mailCollationKey')->willReturn(null);
        }

        return new LoginThrottle(
            new RateLimiterFactory(['id' => 'login_ip', 'policy' => 'sliding_window', 'limit' => self::IP_LIMIT, 'interval' => '15 minutes'], $storage),
            new RateLimiterFactory(['id' => 'login_address', 'policy' => 'sliding_window', 'limit' => self::ADDRESS_LIMIT, 'interval' => '15 minutes'], $storage),
            $this->locks,
            new ArrayAdapter(),
            $users,
            $this->clock,
        );
    }

    /** Seconds the throttle asks to wait, or null when it lets the attempt through (which then counts for nothing). */
    private function refusal(LoginThrottle $throttle, string $email, string $ip): ?int
    {
        try {
            $throttle->finish($throttle->begin($email, $ip), null);
        } catch (LoginRateLimited $refused) {
            return $refused->retryAfterSeconds;
        }

        return null;
    }

    private function wrongPassword(LoginThrottle $throttle, string $email, string $ip): void
    {
        $throttle->finish($throttle->begin($email, $ip), false);
    }

    /**
     * One request through the listener: the refusal it gave before the
     * controller, or null after the controller answered with $status.
     */
    private function answer(LoginThrottleSubscriber $listener, int $status, string $route = 'api_auth_login'): ?Response
    {
        $request = $this->request($route, ['email' => 'ada@example.com', 'password' => 'not-the-password']);
        $event = $this->requestEvent($request);
        $listener->onRequest($event);
        if (null !== $event->getResponse()) {
            return $event->getResponse();
        }
        $listener->onResponse($this->responseEvent($request, $status));

        return null;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(string $route, array $body): Request
    {
        $request = Request::create('/api/v1/auth/login', 'POST', server: ['REMOTE_ADDR' => self::IP, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode($body));
        $request->attributes->set('_route', $route);

        return $request;
    }

    private function requestEvent(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function responseEvent(Request $request, int $status): ResponseEvent
    {
        return new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new JsonResponse([], $status));
    }
}
