<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CodingClient;

use App\Service\CodingClient\CodingLogin;
use App\Service\CodingClient\CodingLoginStatus;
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

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-31 12:00:00');
        $this->login = new CodingLogin($this->clockedRedis($this->clock), $this->clock);
    }

    public function testATerminalGetsTheAccountOnceAfterThePersonAllowedIt(): void
    {
        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE), 'nobody waits yet');
        $this->assertAnswer(CodingLoginStatus::Waiting, null);
        self::assertSame(CodingLoginStatus::Waiting, $this->login->status(self::CODE));

        self::assertTrue($this->login->approve(self::CODE, 42));
        self::assertSame(CodingLoginStatus::Approved, $this->login->status(self::CODE));

        $this->assertAnswer(CodingLoginStatus::Connected, 42);
        self::assertSame(CodingLoginStatus::Connected, $this->login->status(self::CODE));
        $this->assertAnswer(CodingLoginStatus::Expired, null);
    }

    public function testADeniedLoginEndsTheWait(): void
    {
        $this->login->poll(self::CODE, self::IP);

        self::assertTrue($this->login->deny(self::CODE));

        $this->assertAnswer(CodingLoginStatus::Denied, null);
        self::assertSame(CodingLoginStatus::Denied, $this->login->status(self::CODE));
        self::assertFalse($this->login->approve(self::CODE, 42));
    }

    public function testALoginIsDecidedOnce(): void
    {
        $this->login->poll(self::CODE, self::IP);

        self::assertTrue($this->login->approve(self::CODE, 42));
        self::assertFalse($this->login->approve(self::CODE, 43));
        self::assertFalse($this->login->deny(self::CODE));

        $this->assertAnswer(CodingLoginStatus::Connected, 42);
        self::assertFalse($this->login->approve(self::CODE, 43));
    }

    public function testNothingIsAllowedWithoutAWaitingTerminal(): void
    {
        self::assertFalse($this->login->approve(self::CODE, 42));
        self::assertFalse($this->login->deny(self::CODE));

        $this->login->poll(self::CODE, self::IP);
        $this->clock->sleep(30);

        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE), 'the terminal stopped asking');
        self::assertFalse($this->login->approve(self::CODE, 42));
    }

    public function testAnAllowedLoginThatIsNotCollectedLapses(): void
    {
        $this->login->poll(self::CODE, self::IP);
        $this->login->approve(self::CODE, 42);
        $this->clock->sleep(90);

        $this->assertAnswer(CodingLoginStatus::Waiting, null);
    }

    public function testTheTerminalGivesUpAfterTenMinutes(): void
    {
        for ($waited = 0; $waited <= CodingLogin::MAX_WAIT_SECONDS; $waited += 10) {
            $this->assertAnswer(CodingLoginStatus::Waiting, null);
            $this->clock->sleep(10);
        }

        $this->assertAnswer(CodingLoginStatus::Expired, null);
    }

    public function testOneAddressCannotStartEndlessLogins(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            self::assertSame(CodingLoginStatus::Waiting, $this->login->poll(CodingLogin::newCode(), self::IP)['status']);
        }

        self::assertSame(CodingLoginStatus::Denied, $this->login->poll(CodingLogin::newCode(), self::IP)['status']);
        self::assertSame(CodingLoginStatus::Waiting, $this->login->poll(CodingLogin::newCode(), '203.0.113.8')['status']);
        $this->clock->sleep(3601);
        self::assertSame(CodingLoginStatus::Waiting, $this->login->poll(CodingLogin::newCode(), self::IP)['status']);
    }

    #[DataProvider('networks')]
    public function testItTellsWhetherTheTerminalIsInTheSameNetwork(string $terminal, string $browser, ?bool $expected): void
    {
        $this->login->poll(self::CODE, $terminal);

        self::assertSame($expected, $this->login->isSameNetwork(self::CODE, $browser));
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
            $this->login->poll(self::CODE, $ip);
        }

        self::assertSame($expected, $this->login->isSameNetwork(self::CODE, $browser));
    }

    /** @return iterable<string, array{list<string>, string, ?bool}> */
    public static function movingTerminals(): iterable
    {
        yield 'asks from elsewhere later' => [[self::IP, '198.51.100.4', self::IP], self::IP, false];
        yield 'was elsewhere first' => [['198.51.100.4', self::IP], self::IP, false];
        yield 'uses IPv4 and IPv6 of one connection' => [[self::IP, '2001:db8:1:2::a', self::IP], '2001:db8:1:2::b', true];
        yield 'uses IPv6 from elsewhere' => [[self::IP, '2001:db8:1:9::a'], '2001:db8:1:2::b', false];
        yield 'moves again and again' => [[self::IP, '198.51.100.4', '198.51.100.5', '198.51.100.6'], '198.51.100.6', false];
    }

    public function testAnotherAddressOfOneIpv6ConnectionStartsNoFreshCount(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->login->poll(CodingLogin::newCode(), sprintf('2001:db8:1:2::%x', $i + 1));
        }

        self::assertSame(CodingLoginStatus::Denied, $this->login->poll(CodingLogin::newCode(), '2001:db8:1:2::ffff')['status']);
        self::assertSame(CodingLoginStatus::Waiting, $this->login->poll(CodingLogin::newCode(), '2001:db8:1:3::1')['status']);
    }

    public function testTheNetworkOfAnUnknownCodeIsUnknown(): void
    {
        self::assertNull($this->login->isSameNetwork(self::CODE, self::IP));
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
        self::assertSame(['status' => $status, 'userId' => $userId], $this->login->poll(self::CODE, self::IP));
    }
}
