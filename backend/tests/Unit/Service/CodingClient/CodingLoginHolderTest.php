<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CodingClient;

use App\Service\CodingClient\ClientNetwork;
use App\Service\CodingClient\CodingLogin;
use App\Service\CodingClient\CodingLoginHolder;
use App\Service\CodingClient\CodingLoginStatus;
use App\Service\Infrastructure\RedisService;
use App\Tests\Support\ClockedRedis;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CodingLoginHolderTest extends TestCase
{
    use ClockedRedis;

    private const CODE = '7K3MPQ9XWR2T';

    private MockClock $clock;
    private RedisService $redis;
    private CodingLogin $login;
    private CodingLoginHolder $holder;
    private int $expiresAt;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-31 12:00:00');
        $this->redis = $this->clockedRedis($this->clock);
        $this->login = new CodingLogin($this->redis, $this->clock);
        $this->holder = new CodingLoginHolder($this->redis, $this->login, $this->clock);
        $this->expiresAt = $this->clock->now()->getTimestamp() + CodingLogin::MAX_WAIT_SECONDS;
    }

    public function testTheProgramThatAskedFirstGoesOnAsking(): void
    {
        $proof = $this->hold('');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $proof);
        self::assertSame($proof, $this->hold((string) $proof));
        self::assertNotSame($proof, $this->holder->hold(CodingLogin::newCode(), $this->expiresAt, ''), 'each login has its own');
    }

    public function testASecondProgramEndsTheLoginForBoth(): void
    {
        foreach (['', 'made up', '-'] as $proofOfTheOther) {
            $this->setUp();
            $proof = (string) $this->hold('');
            $this->login->poll(self::CODE, $this->expiresAt, ClientNetwork::of('203.0.113.7'));
            $this->login->approve(self::CODE, 42, ClientNetwork::of('203.0.113.7'), true);

            self::assertNull($this->hold($proofOfTheOther));

            self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE));
            self::assertNull($this->hold($proof));
        }
    }

    /** The first program had shown its proof already when the second one asked. */
    public function testASecondProgramStopsAQuestionThatIsOnItsWay(): void
    {
        $here = ClientNetwork::of('203.0.113.7');
        $proof = (string) $this->hold('');
        $this->login->poll(self::CODE, $this->expiresAt, $here);
        $this->login->approve(self::CODE, 42, $here, true);

        self::assertSame($proof, $this->hold($proof));
        self::assertNull($this->hold(''));

        self::assertSame(['status' => CodingLoginStatus::Expired, 'userId' => null], $this->login->poll(self::CODE, $this->expiresAt, $here));
        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE));
    }

    /** Both saw a login nobody held yet. */
    public function testOfTwoFirstQuestionsAtTheSameMomentNeitherHoldsTheLogin(): void
    {
        $other = null;
        $late = $this->createStub(RedisService::class);
        $late->method('get')->willReturnCallback(function (string $key) use (&$other): ?string {
            $value = $this->redis->get($key);
            $other ??= $this->hold('');

            return $value;
        });
        $late->method('setIfAbsent')->willReturnCallback($this->redis->setIfAbsent(...));
        $late->method('set')->willReturnCallback($this->redis->set(...));

        self::assertNull((new CodingLoginHolder($late, $this->login, $this->clock))->hold(self::CODE, $this->expiresAt, ''));
        self::assertNotNull($other);
        self::assertNull($this->hold($other));
    }

    public function testALoginThatIsOverIsHeldByNobody(): void
    {
        $this->clock->sleep(CodingLogin::MAX_WAIT_SECONDS);

        self::assertSame('', $this->hold(''));
        self::assertSame('', $this->hold(''), 'the caller says that the time is over');
    }

    private function hold(string $proof): ?string
    {
        return $this->holder->hold(self::CODE, $this->expiresAt, $proof);
    }
}
