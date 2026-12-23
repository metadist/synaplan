<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Email;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Email\MailSearchSince;
use App\Service\Prompt\TimeContextBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * A period word in a stored mail search becomes a day only when the search
 * runs, on the user's wall clock.
 */
final class MailSearchSinceTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function periods(): iterable
    {
        // Wednesday 16 December 2026.
        yield 'fixed day stays' => ['2026-12-01', '2026-12-01'];
        yield 'today' => ['today', '2026-12-16'];
        yield 'yesterday' => ['yesterday', '2026-12-15'];
        yield 'this week starts Monday' => ['this_week', '2026-12-14'];
        yield 'last week' => ['last_week', '2026-12-07'];
        yield 'spaces and case' => ['Last Week', '2026-12-07'];
        yield 'this month' => ['this_month', '2026-12-01'];
        yield 'last month' => ['last_month', '2026-11-01'];
        yield 'this year' => ['this_year', '2026-01-01'];
        yield 'last year' => ['last_year', '2025-01-01'];
        yield 'last 3 days' => ['last_3_days', '2026-12-13'];
        yield 'last 1 day' => ['last_1_day', '2026-12-15'];
        yield 'last 2 weeks' => ['last_2_weeks', '2026-12-02'];
        yield 'last 3 months' => ['last_3_months', '2026-09-16'];
        yield 'zero days' => ['last_0_days', null];
        yield 'day with a time' => ['2026-12-07T00:00:00', '2026-12-07'];
        yield 'day with a time and zone' => ['2026-12-07T09:30:00+01:00', '2026-12-07'];
        yield 'impossible day' => ['2026-02-30', null];
        yield 'unknown word' => ['recently', null];
    }

    #[DataProvider('periods')]
    public function testPeriodBecomesItsFirstDay(string $since, ?string $expected): void
    {
        $now = new \DateTimeImmutable('2026-12-16 10:00', new \DateTimeZone('Europe/Berlin'));

        self::assertSame($expected, MailSearchSince::at($since, $now));
    }

    public function testLastWeekOnSundayIsTheWeekBefore(): void
    {
        $sunday = new \DateTimeImmutable('2026-12-20 18:00', new \DateTimeZone('Europe/Berlin'));

        self::assertSame('2026-12-07', MailSearchSince::at('last_week', $sunday));
    }

    public function testAMonthBackEndsOnTheLastDayOfAShorterMonth(): void
    {
        $now = new \DateTimeImmutable('2026-03-31 10:00', new \DateTimeZone('Europe/Berlin'));

        self::assertSame('2026-02-28', MailSearchSince::at('last_1_month', $now));
    }

    public function testThePeriodFollowsTheUsersClockNotTheServers(): void
    {
        // 23:30 UTC on Sunday is already Monday 00:30 in Berlin.
        $clock = new MockClock(new \DateTimeImmutable('2026-12-20 23:30', new \DateTimeZone('UTC')));
        $user = new User();
        $user->setUserDetails(['timezone' => 'Europe/Berlin']);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        $since = new MailSearchSince($users, new TimeContextBuilder($clock), new NullLogger());

        self::assertSame('2026-12-14', $since->resolve('last_week', 7));
        self::assertSame('2026-12-20', $since->resolve('yesterday', 7));
        self::assertNull($since->resolve(null, 7));
    }
}
