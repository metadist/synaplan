<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\User;
use App\Service\Billing\BillingMonth;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The billing month is the span one included budget covers, and the span a
 * closed month takes credit for. Months must follow each other without a gap
 * and without an overlap, or usage would be counted twice or not at all.
 */
final class BillingMonthTest extends TestCase
{
    public function testAnAccountWithoutASubscriptionUsesTheCalendarMonth(): void
    {
        $month = (new BillingMonth())->containing(new User(), (int) strtotime('2028-02-17 10:30:00 UTC'));

        self::assertSame([(int) strtotime('2028-02-01 00:00:00 UTC'), (int) strtotime('2028-02-29 23:59:59 UTC')], $month);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function anchoredMonths(): iterable
    {
        yield 'on the anchor day' => ['2026-11-20', '2026-12-20 00:00:00', '2026-12-20', '2027-01-19'];
        yield 'the day before the anchor day' => ['2026-11-20', '2026-12-19 23:59:59', '2026-11-20', '2026-12-19'];
        yield 'over the turn of the year' => ['2026-11-20', '2027-01-05 12:00:00', '2026-12-20', '2027-01-19'];
        yield 'an anchor on the first' => ['2026-10-01', '2026-12-11 12:00:00', '2026-12-01', '2026-12-31'];
        yield 'an anchor on the 31st in a month of 30 days' => ['2026-10-31', '2026-11-30 08:00:00', '2026-11-30', '2026-12-30'];
        yield 'an anchor on the 31st in February' => ['2026-10-31', '2027-02-28 08:00:00', '2027-02-28', '2027-03-30'];
        yield 'an anchor on the 31st early in March' => ['2026-10-31', '2027-03-05 08:00:00', '2027-02-28', '2027-03-30'];
    }

    #[DataProvider('anchoredMonths')]
    public function testASubscriptionAnchorsTheMonthOnItsStartDay(string $subscribedOn, string $at, string $firstDay, string $lastDay): void
    {
        $month = (new BillingMonth())->containing($this->subscriber($subscribedOn), (int) strtotime($at.' UTC'));

        self::assertSame([$firstDay.' 00:00:00', $lastDay.' 23:59:59'], [gmdate('Y-m-d H:i:s', $month[0]), gmdate('Y-m-d H:i:s', $month[1])]);
    }

    public function testMonthsFollowEachOtherWithoutAGapForEveryAnchorDay(): void
    {
        $billingMonth = new BillingMonth();

        // Walk three years of months for each anchor day, and for no anchor at all.
        foreach ([null, ...range(1, 31)] as $anchorDay) {
            $user = null === $anchorDay ? new User() : $this->subscriber(sprintf('2026-01-%02d', $anchorDay));
            [$start, $end] = $billingMonth->containing($user, (int) strtotime('2026-03-15 12:00:00 UTC'));

            for ($walked = 0; $walked < 36; ++$walked) {
                self::assertLessThan($end, $start);
                self::assertSame([$start, $end], $billingMonth->containing($user, $end), 'the last second belongs to its month');
                [$nextStart, $nextEnd] = $billingMonth->containing($user, $end + 1);
                self::assertSame($end + 1, $nextStart, sprintf('anchor day %s: the month after %s starts one second later', $anchorDay ?? 'none', gmdate('Y-m-d', $end)));
                [$start, $end] = [$nextStart, $nextEnd];
            }
        }
    }

    public function testAStartThatIsNoTimeFallsBackToTheCalendarMonth(): void
    {
        $user = new User();
        $user->setPaymentDetails(['subscription' => ['subscription_start' => 'soon']]);

        self::assertSame(
            [(int) strtotime('2026-12-01 00:00:00 UTC'), (int) strtotime('2026-12-31 23:59:59 UTC')],
            (new BillingMonth())->containing($user, (int) strtotime('2026-12-11 12:00:00 UTC')),
        );
    }

    private function subscriber(string $subscribedOn): User
    {
        $user = new User();
        $user->setPaymentDetails(['subscription' => ['subscription_start' => strtotime($subscribedOn.' 08:00:00 UTC')]]);

        return $user;
    }
}
