<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CodingClient;

use App\Service\CodingClient\ClientNetwork;
use App\Service\CodingClient\CodingLogin;
use App\Service\CodingClient\CodingLoginMovedException;
use App\Service\CodingClient\CodingLoginStatus;
use App\Service\Infrastructure\RedisService;
use App\Tests\Support\ClockedRedis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CodingLoginTest extends TestCase
{
    use ClockedRedis;

    private const CODE = '7K3MPQ9XWR2T';
    private const IP = '203.0.113.7';

    private MockClock $clock;
    private CodingLogin $login;
    private int $expiresAt;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-31 12:00:00');
        $this->login = new CodingLogin($this->clockedRedis($this->clock), $this->clock);
        $this->expiresAt = $this->clock->now()->getTimestamp() + CodingLogin::MAX_WAIT_SECONDS;
    }

    public function testATerminalGetsTheAccountOnceAfterThePersonAllowedIt(): void
    {
        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE), 'nobody waits yet');
        $this->assertAnswer(CodingLoginStatus::Waiting, null);
        self::assertSame(CodingLoginStatus::Waiting, $this->login->status(self::CODE));

        self::assertTrue($this->login->approve(self::CODE, 42, self::here(), true));
        self::assertSame(CodingLoginStatus::Approved, $this->login->status(self::CODE));

        $this->assertAnswer(CodingLoginStatus::Approved, 42);
        $this->assertAnswer(CodingLoginStatus::Expired, null);
        self::assertSame(CodingLoginStatus::Approved, $this->login->status(self::CODE), 'the key is still being made');

        $this->login->finish(self::CODE, true);
        self::assertSame(CodingLoginStatus::Connected, $this->login->status(self::CODE));
        $this->assertAnswer(CodingLoginStatus::Expired, null);
    }

    public function testALoginWithoutAKeyIsNotConnected(): void
    {
        $this->ask();
        $this->login->approve(self::CODE, 42, self::here(), true);
        $this->assertAnswer(CodingLoginStatus::Approved, 42);

        $this->login->finish(self::CODE, false);

        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE));
        $this->assertAnswer(CodingLoginStatus::Expired, null);
    }

    public function testALoginWhoseKeyNeverComesLapses(): void
    {
        $this->ask();
        $this->login->approve(self::CODE, 42, self::here(), true);
        $this->assertAnswer(CodingLoginStatus::Approved, 42);
        $this->clock->sleep(61);

        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE), 'the server died in between');
    }

    public function testAnEndedLoginIsNotCollectedAnyMore(): void
    {
        $this->ask();
        $this->login->approve(self::CODE, 42, self::here(), true);

        $this->login->abandon(self::CODE);

        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE));
        $this->assertAnswer(CodingLoginStatus::Expired, null);
    }

    /** The question had passed every check before the login was ended, and arrives after it. */
    public function testALateQuestionDoesNotOpenAnEndedLoginAgain(): void
    {
        $this->ask();
        $this->login->abandon(self::CODE);

        $this->ask();

        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE));
        self::assertFalse($this->login->approve(self::CODE, 42, self::here(), true));
        self::assertFalse($this->login->deny(self::CODE));
    }

    public function testACollectedLoginIsNotEndedAnyMore(): void
    {
        $this->ask();
        $this->login->approve(self::CODE, 42, self::here(), true);
        $this->assertAnswer(CodingLoginStatus::Approved, 42);

        $this->login->abandon(self::CODE);
        self::assertSame(CodingLoginStatus::Approved, $this->login->status(self::CODE), 'the key is still being made');
        $this->login->finish(self::CODE, true);

        self::assertSame(CodingLoginStatus::Connected, $this->login->status(self::CODE));
    }

    public function testADeniedLoginStaysDenied(): void
    {
        $this->ask();
        $this->login->deny(self::CODE);

        $this->login->abandon(self::CODE);

        self::assertSame(CodingLoginStatus::Denied, $this->login->status(self::CODE));
    }

    public function testADeniedLoginEndsTheWait(): void
    {
        $this->ask();

        self::assertTrue($this->login->deny(self::CODE));

        $this->assertAnswer(CodingLoginStatus::Denied, null);
        self::assertSame(CodingLoginStatus::Denied, $this->login->status(self::CODE));
        self::assertFalse($this->login->approve(self::CODE, 42, self::here(), true));
    }

    public function testALoginIsDecidedOnce(): void
    {
        $this->ask();

        self::assertTrue($this->login->approve(self::CODE, 42, self::here(), true));
        self::assertFalse($this->login->approve(self::CODE, 43, self::here(), true));
        self::assertFalse($this->login->deny(self::CODE));

        $this->assertAnswer(CodingLoginStatus::Approved, 42);
        self::assertFalse($this->login->approve(self::CODE, 43, self::here(), true));
    }

    /**
     * Two requests that both saw a waiting login before either decided: the
     * second one must not overwrite the first, and a collected login must not
     * come back.
     */
    public function testOfTwoDecisionsAtTheSameMomentTheFirstCounts(): void
    {
        foreach ([[null, 42, CodingLoginStatus::Denied], [42, null, CodingLoginStatus::Approved]] as [$first, $second, $expected]) {
            $clock = new MockClock('2026-12-31 12:00:00');
            $redis = $this->clockedRedis($clock);
            $login = new CodingLogin($redis, $clock);
            $login->poll(self::CODE, $this->expiresAt, self::here());
            $decide = static fn (CodingLogin $by, ?int $userId): bool => null === $userId ? $by->deny(self::CODE) : $by->approve(self::CODE, $userId, self::here(), true);
            $late = $this->createStub(RedisService::class);
            $decided = false;
            $late->method('get')->willReturnCallback(static function (string $key) use ($redis, $login, $decide, $first, &$decided): ?string {
                $value = $redis->get($key);
                // The other request decides after this one read the state.
                if (!$decided && str_contains($key, ':wait:')) {
                    $decided = $decide($login, $first);
                    self::assertTrue($decided);
                }

                return $value;
            });
            $late->method('setIfAbsent')->willReturnCallback($redis->setIfAbsent(...));
            $late->method('sMembers')->willReturnCallback($redis->sMembers(...));

            self::assertFalse($decide(new CodingLogin($late, $clock), $second));
            self::assertSame($expected, $login->status(self::CODE));
        }
    }

    public function testOfTwoQuestionsAtTheSameMomentOneCollects(): void
    {
        $redis = $this->clockedRedis($this->clock);
        $login = new CodingLogin($redis, $this->clock);
        $login->poll(self::CODE, $this->expiresAt, self::here());
        $login->approve(self::CODE, 42, self::here(), true);
        $other = null;
        $late = $this->createStub(RedisService::class);
        $late->method('get')->willReturnCallback(function (string $key) use ($redis, $login, &$other): ?string {
            $value = $redis->get($key);
            $other ??= $login->poll(self::CODE, $this->expiresAt, self::here());

            return $value;
        });
        $late->method('setIfAbsent')->willReturnCallback($redis->setIfAbsent(...));

        self::assertSame(['status' => CodingLoginStatus::Expired, 'userId' => null], (new CodingLogin($late, $this->clock))->poll(self::CODE, $this->expiresAt, self::here()));
        self::assertSame(['status' => CodingLoginStatus::Approved, 'userId' => 42], $other);
    }

    public function testNothingIsAllowedWithoutAWaitingTerminal(): void
    {
        self::assertFalse($this->login->approve(self::CODE, 42, self::here(), true));
        self::assertFalse($this->login->deny(self::CODE));

        $this->ask();
        $this->clock->sleep(30);

        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE), 'the terminal stopped asking');
        self::assertFalse($this->login->approve(self::CODE, 42, self::here(), true));
    }

    public function testAnAllowedLoginThatIsNotCollectedLapses(): void
    {
        $this->ask();
        $this->login->approve(self::CODE, 42, self::here(), true);
        $this->clock->sleep(61);

        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE));
        $this->assertAnswer(CodingLoginStatus::Expired, null);
        self::assertFalse($this->login->approve(self::CODE, 42, self::here(), true));
    }

    public function testTheTerminalGivesUpAfterTenMinutes(): void
    {
        for ($waited = 0; $waited < CodingLogin::MAX_WAIT_SECONDS; $waited += 10) {
            $this->assertAnswer(CodingLoginStatus::Waiting, null);
            $this->clock->sleep(10);
        }

        $this->assertAnswer(CodingLoginStatus::Expired, null);
        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE));
    }

    public function testAPauseDoesNotMakeALoginLastLonger(): void
    {
        $this->ask();
        $this->clock->sleep(300);
        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE), 'nobody asks');
        $this->assertAnswer(CodingLoginStatus::Waiting, null);
        self::assertSame(CodingLoginStatus::Waiting, $this->login->status(self::CODE), 'the terminal is back');

        $this->clock->sleep(300);

        $this->assertAnswer(CodingLoginStatus::Expired, null);
        self::assertFalse($this->login->approve(self::CODE, 42, self::here(), true));
    }

    /** The address in the browser says until when the login is open. A late click on Allow must not add to it. */
    public function testADecisionGivesTheTerminalNoMoreTime(): void
    {
        $this->clock->sleep(590);
        $this->ask();
        $this->clock->sleep(9);
        self::assertTrue($this->login->approve(self::CODE, 42, self::here(), true));
        $this->clock->sleep(1);

        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE), 'the page says so at once');
        $this->assertAnswer(CodingLoginStatus::Expired, null);
    }

    /** The key is made after the terminal asked, so the page waits for it past the ten minutes. */
    public function testALoginCollectedInTheLastSecondStillEnds(): void
    {
        $this->clock->sleep(599);
        $this->ask();
        self::assertTrue($this->login->approve(self::CODE, 42, self::here(), true));
        $this->assertAnswer(CodingLoginStatus::Approved, 42);
        $this->clock->sleep(5);
        self::assertSame(CodingLoginStatus::Approved, $this->login->status(self::CODE));

        $this->login->finish(self::CODE, true);

        self::assertSame(CodingLoginStatus::Connected, $this->login->status(self::CODE));
    }

    public function testAUsedCodeStaysUsed(): void
    {
        $this->ask();
        $this->login->approve(self::CODE, 42, self::here(), true);
        $this->assertAnswer(CodingLoginStatus::Approved, 42);
        $this->login->finish(self::CODE, true);

        for ($waited = 0; $waited < 7200; $waited += 60) {
            $this->clock->sleep(60);
            $this->assertAnswer(CodingLoginStatus::Expired, null);
            self::assertFalse($this->login->approve(self::CODE, 43, self::here(), true));
        }
    }

    public function testOneAddressCannotStartEndlessLogins(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            self::assertSame(CodingLoginStatus::Waiting, $this->ask(self::IP, CodingLogin::newCode())['status']);
        }

        self::assertSame(CodingLoginStatus::Denied, $this->ask(self::IP, CodingLogin::newCode())['status']);
        self::assertSame(CodingLoginStatus::Waiting, $this->ask('203.0.113.8', CodingLogin::newCode())['status']);
        $this->clock->sleep(3601);
        $this->expiresAt += 3601;
        self::assertSame(CodingLoginStatus::Waiting, $this->ask(self::IP, CodingLogin::newCode())['status']);
    }

    #[DataProvider('networks')]
    public function testItTellsWhetherTheTerminalIsInTheSameNetwork(string $terminal, string $browser, ?bool $expected): void
    {
        $this->ask($terminal);

        self::assertSame($expected, $this->login->isSameNetwork(self::CODE, ClientNetwork::of($browser)));
    }

    /** @return iterable<string, array{string, string, ?bool}> */
    public static function networks(): iterable
    {
        yield 'the same address' => [self::IP, self::IP, true];
        yield 'another address' => [self::IP, '198.51.100.4', false];
        yield 'two addresses of one IPv6 connection' => ['2001:db8:1:2::a', '2001:db8:1:2:ffff::b', true];
        yield 'two IPv6 connections' => ['2001:db8:1:2::a', '2001:db8:1:3::a', false];
        yield 'IPv4 and IPv6 cannot be compared' => [self::IP, '2001:db8:1:2::a', null];
        yield 'an IPv4 address written as IPv6' => ['::ffff:'.self::IP, self::IP, true];
        yield 'two IPv4 addresses written as IPv6' => ['::ffff:'.self::IP, '::ffff:198.51.100.4', false];
    }

    /** @param list<string> $questions */
    #[DataProvider('movingTerminals')]
    public function testEveryQuestionOfTheTerminalCountsForTheNetwork(array $questions, string $browser, ?bool $expected): void
    {
        foreach ($questions as $ip) {
            $this->ask($ip);
        }

        self::assertSame($expected, $this->login->isSameNetwork(self::CODE, ClientNetwork::of($browser)));
    }

    /** @return iterable<string, array{list<string>, string, ?bool}> */
    public static function movingTerminals(): iterable
    {
        yield 'asks from elsewhere later' => [[self::IP, '198.51.100.4', self::IP], self::IP, false];
        yield 'was elsewhere first' => [['198.51.100.4', self::IP], self::IP, false];
        yield 'uses IPv4 too, which says nothing about this browser' => [[self::IP, '2001:db8:1:2::a', self::IP], '2001:db8:1:2::b', null];
        yield 'uses IPv6 from elsewhere' => [[self::IP, '2001:db8:1:9::a'], '2001:db8:1:2::b', false];
        yield 'moves again and again' => [[self::IP, '198.51.100.4', '198.51.100.5', '198.51.100.6'], '198.51.100.6', false];
    }

    /** @param list<string> $questions */
    #[DataProvider('looks')]
    public function testThePersonLooksAgainWhenTheTerminalMoved(array $questions, ?bool $shown, bool $expected): void
    {
        foreach ($questions as $ip) {
            $this->ask($ip);
        }

        if ($expected) {
            $this->expectException(CodingLoginMovedException::class);
        }
        self::assertTrue($this->login->approve(self::CODE, 42, self::here(), $shown));
    }

    /** @return iterable<string, array{list<string>, ?bool, bool}> */
    public static function looks(): iterable
    {
        $elsewhere = '198.51.100.4';
        $unknown = '2001:db8:1:2::a';
        yield 'still here' => [[self::IP], true, false];
        yield 'moved away after no warning' => [[self::IP, $elsewhere], true, true];
        yield 'moved away after a weaker warning' => [[$unknown, $elsewhere], null, true];
        yield 'elsewhere, and the person knew' => [[$elsewhere], false, false];
        yield 'cannot be told, and the person knew' => [[$unknown], null, false];
        yield 'cannot be told any more' => [[$unknown], true, true];
        yield 'was here, and something cannot be told now' => [[self::IP, $unknown], true, true];
    }

    /** Behind a proxy Synaplan does not know, everybody has its address, and the person is told that it says nothing. */
    public function testAnAddressThatMayBeAProxyProvesNothing(): void
    {
        $proxy = ClientNetwork::of(self::IP, false);
        $this->login->poll(self::CODE, $this->expiresAt, $proxy);

        self::assertNull($this->login->isSameNetwork(self::CODE, $proxy));
        self::assertFalse($this->login->isSameNetwork(self::CODE, ClientNetwork::of('198.51.100.4')));
        try {
            $this->login->approve(self::CODE, 42, $proxy, true);
            self::fail('The person was told something else.');
        } catch (CodingLoginMovedException) {
            self::assertTrue($this->login->approve(self::CODE, 42, $proxy, null));
        }

        self::assertSame(['status' => CodingLoginStatus::Waiting, 'userId' => null], $this->ask(), 'the same address, seen another way');
        self::assertSame(['status' => CodingLoginStatus::Approved, 'userId' => 42], $this->login->poll(self::CODE, $this->expiresAt, $proxy));
    }

    public function testLeavingTheProxyOutStartsNoFreshCount(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->login->poll(CodingLogin::newCode(), $this->expiresAt, ClientNetwork::of(self::IP, 0 === $i % 2));
        }

        self::assertSame(CodingLoginStatus::Denied, $this->ask(self::IP, CodingLogin::newCode())['status']);
    }

    public function testOnlyTheTerminalThePersonWasToldAboutCollects(): void
    {
        $this->ask();
        $this->login->approve(self::CODE, 42, self::here(), true);
        $elsewhere = ['198.51.100.4', '2001:db8:1:2::a'];

        foreach ($elsewhere as $ip) {
            self::assertSame(['status' => CodingLoginStatus::Waiting, 'userId' => null], $this->ask($ip));
        }
        self::assertSame(CodingLoginStatus::Approved, $this->login->status(self::CODE), 'nothing was collected');
        $this->assertAnswer(CodingLoginStatus::Approved, 42);
        self::assertSame(['status' => CodingLoginStatus::Expired, 'userId' => null], $this->ask('::ffff:'.self::IP), 'once');
    }

    public function testATerminalThatStaysAwayAfterTheDecisionGetsNothing(): void
    {
        $this->ask();
        $this->login->approve(self::CODE, 42, self::here(), true);
        self::assertSame(CodingLoginStatus::Waiting, $this->ask('198.51.100.4')['status']);
        $this->clock->sleep(61);

        self::assertSame(CodingLoginStatus::Expired, $this->ask('198.51.100.4')['status']);
        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE));
    }

    /**
     * Behind a pool of addresses each question may come from another one. All
     * that asked before the person decided may collect. One that only comes
     * afterwards may not, however many there were.
     */
    public function testATerminalThatMovesCollectsFromWhereItAskedBefore(): void
    {
        $pool = ['198.51.100.4', '198.51.100.5', '198.51.100.6', '198.51.100.7'];
        foreach ($pool as $ip) {
            $this->ask($ip);
        }
        self::assertTrue($this->login->approve(self::CODE, 42, self::here(), false));

        self::assertSame(['status' => CodingLoginStatus::Waiting, 'userId' => null], $this->ask('198.51.100.8'));
        self::assertSame(['status' => CodingLoginStatus::Approved, 'userId' => 42], $this->ask('198.51.100.7'));
    }

    /**
     * While one question is being answered another one comes from elsewhere.
     * Whichever is written last, the person is told about both networks.
     */
    public function testOfTwoQuestionsAtTheSameMomentNeitherHidesTheOther(): void
    {
        foreach (['get', 'sAdd', 'expire', 'set'] as $moment) {
            $redis = $this->clockedRedis($this->clock);
            $login = new CodingLogin($redis, $this->clock);
            $login->poll(self::CODE, $this->expiresAt, self::here());
            $elsewhere = null;
            $late = $this->createStub(RedisService::class);
            foreach (['get', 'sAdd', 'expire', 'set'] as $method) {
                $late->method($method)->willReturnCallback(function (mixed ...$arguments) use ($redis, $login, $method, $moment, &$elsewhere): mixed {
                    $value = $redis->{$method}(...$arguments);
                    if ($method === $moment) {
                        $elsewhere ??= $login->poll(self::CODE, $this->expiresAt, ClientNetwork::of('198.51.100.4'));
                    }

                    return $value;
                });
            }

            (new CodingLogin($late, $this->clock))->poll(self::CODE, $this->expiresAt, self::here());

            self::assertSame(['status' => CodingLoginStatus::Waiting, 'userId' => null], $elsewhere, $moment);
            self::assertFalse($login->isSameNetwork(self::CODE, self::here()), 'another question after '.$moment);
        }
    }

    public function testAnotherAddressOfOneIpv6ConnectionStartsNoFreshCount(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->ask(sprintf('2001:db8:1:2::%x', $i + 1), CodingLogin::newCode());
        }

        self::assertSame(CodingLoginStatus::Denied, $this->ask('2001:db8:1:2::ffff', CodingLogin::newCode())['status']);
        self::assertSame(CodingLoginStatus::Waiting, $this->ask('2001:db8:1:3::1', CodingLogin::newCode())['status']);
    }

    public function testTheNetworkOfAnUnknownCodeIsUnknown(): void
    {
        self::assertNull($this->login->isSameNetwork(self::CODE, self::here()));
    }

    public function testCodesAreRandomAndWellFormed(): void
    {
        $codes = array_map(static fn (): string => CodingLogin::newCode(), range(1, 200));

        self::assertCount(200, array_unique($codes));
        foreach ($codes as $code) {
            self::assertTrue(CodingLogin::isCode($code), $code);
        }
        foreach (['', '7K3MPQ9XWR2', '7K3MPQ9XWR2TT', '7k3mpq9xwr2t', '0K3MPQ9XWR2T', "7K3MPQ9XWR2T\n"] as $other) {
            self::assertFalse(CodingLogin::isCode($other), $other);
        }
    }

    private function assertAnswer(CodingLoginStatus $status, ?int $userId): void
    {
        self::assertSame(['status' => $status, 'userId' => $userId], $this->ask());
    }

    private static function here(): ClientNetwork
    {
        return ClientNetwork::of(self::IP);
    }

    /** @return array{status: CodingLoginStatus, userId: ?int} the answer to a question of the terminal */
    private function ask(string $ip = self::IP, string $code = self::CODE): array
    {
        return $this->login->poll($code, $this->expiresAt, ClientNetwork::of($ip));
    }
}
