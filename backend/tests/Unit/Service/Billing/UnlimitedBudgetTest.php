<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Subscription;
use App\Entity\User;
use App\Model\ReloadStatus;
use App\Model\ReloadTotals;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Service\Billing\CostBudgetCalculator;
use App\Tests\Support\CostBudgetDoubles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * An included budget of 0 means no limit, whatever the account paid on top.
 * A reload credit or a top-up must never turn an unlimited account into a
 * limited one, and such an account never reloads (money rules M6 and M9).
 */
final class UnlimitedBudgetTest extends TestCase
{
    use CostBudgetDoubles;

    /** 2026-12-11 12:00:00 UTC, the middle of a billing month. */
    private const NOW = 1_796_990_400;

    private const MARKUP_PERCENT = 10.0;

    public function testAnIncludedBudgetOfZeroWithACreditOfTenStaysUnlimited(): void
    {
        $paid = new ReloadTotals('10.00', self::NOW - 3600, null);

        foreach ([0.0, 9.0, 5000.0] as $rawCost) {
            $status = $this->calculator(included: 0.0, rawCost: $rawCost, reloads: $paid)->status($this->account(), self::MARKUP_PERCENT);

            self::assertTrue($status['allowed'], 'allowed at a raw cost of '.$rawCost);
            self::assertSame('0.00', $status['budget'], 'the credit does not become a budget');
            self::assertSame('0.00', $status['remaining']);
            self::assertSame(0.0, $status['percent']);
            self::assertSame('0.00', $status['included_budget']);
            self::assertSame('10.00', $status['credit_balance'], 'the credit is still the account\'s');
        }
    }

    public function testAnIncludedBudgetOfZeroWithATopUpInThisBillingMonthStaysUnlimited(): void
    {
        $status = $this->calculator(included: 0.0, rawCost: 200.0, topups: 100.0)->status($this->account(), self::MARKUP_PERCENT);

        self::assertTrue($status['allowed'], 'raw 200 at 10 % is 220 charged, over the top-up of 100, and still allowed');
        self::assertSame('0.00', $status['budget']);
        self::assertSame('100.00', $status['topups'], 'the top-up is still reported');
        self::assertSame('220.00', $status['used_cost']);
    }

    public function testALevelWithoutAPlanRowIsUnlimitedToo(): void
    {
        $status = $this->calculator(included: null, rawCost: 50.0, topups: 100.0, reloads: new ReloadTotals('10.00', self::NOW - 3600, null))
            ->status($this->account(), self::MARKUP_PERCENT);

        self::assertTrue($status['allowed']);
        self::assertSame('0.00', $status['budget']);
        self::assertNull($status['reload']);
    }

    public function testAnOptedInAccountWithAnIncludedBudgetOfZeroGetsNoReload(): void
    {
        $optedIn = $this->account(
            paymentDetails: [
                'subscription' => ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'active'],
                'reload' => ['amount_eur' => 30, 'auto' => true, 'consent_at' => self::NOW - 86400, 'consent_source' => 'plan_page', 'consent_subscription_id' => 'sub_test_pro'],
            ],
        );

        $unlimited = $this->calculator(included: 0.0, rawCost: 5000.0)->status($optedIn, self::MARKUP_PERCENT);
        $limited = $this->calculator(included: 3.0, rawCost: 1.0)->status($optedIn, self::MARKUP_PERCENT);

        self::assertNull($unlimited['reload'], 'nothing to reload on a plan without a budget limit');
        self::assertSame(['amount_eur' => 30, 'auto' => true, 'state' => 'none'], $limited['reload'], 'the same account on a limited plan has its reload');
    }

    public function testAnOpenReloadDoesNotLimitAnUnlimitedAccount(): void
    {
        $status = $this->calculator(included: 0.0, rawCost: 5000.0, reloads: new ReloadTotals('0.00', null, ReloadStatus::Failed))
            ->status($this->account(), self::MARKUP_PERCENT);

        self::assertTrue($status['allowed']);
        self::assertNull($status['reload']);
    }

    public function testALevelWithABudgetAndNoPayerIsLimitedAtItsBudgetAndNeverReloads(): void
    {
        $demo = $this->account(level: 'BUSINESS');

        // 2,272.72 raw at 10 % is 2,499.99 charged: one cent under the budget.
        $under = $this->calculator(included: 2500.0, rawCost: 2272.72)->status($demo, self::MARKUP_PERCENT);
        // 2,272.73 raw at 10 % is 2,500.003 charged: over it.
        $over = $this->calculator(included: 2500.0, rawCost: 2272.73)->status($demo, self::MARKUP_PERCENT);

        self::assertTrue($under['allowed']);
        self::assertFalse($over['allowed'], 'limited at 2,500');
        self::assertSame('2500.00', $over['budget']);
        self::assertSame('2500.00', $over['included_budget']);
        self::assertSame('0.00', $over['credit_balance']);
        self::assertSame('0.00', $over['remaining']);
        self::assertSame(['amount_eur' => null, 'auto' => false, 'state' => 'none'], $over['reload'], 'no payer and no reload amount: nothing reloads by itself');
    }

    public function testAnAccountWithoutAPayerDoesNotReloadEvenWhenItsStoredSettingSaysSo(): void
    {
        $noPayer = $this->account(
            paymentDetails: ['reload' => ['amount_eur' => 50, 'auto' => true, 'consent_at' => self::NOW - 60, 'consent_source' => 'plan_page', 'consent_subscription_id' => 'sub_test_gone']],
        );

        $status = $this->calculator(included: 2500.0, rawCost: 2272.73)->status($noPayer, self::MARKUP_PERCENT);

        self::assertFalse($status['allowed']);
        self::assertSame(['amount_eur' => 50, 'auto' => false, 'state' => 'none'], $status['reload']);
    }

    /**
     * @param float|null $included the plan row's monthly budget; null when the level has no plan row
     */
    private function calculator(?float $included, float $rawCost, float $topups = 0.0, ?ReloadTotals $reloads = null): CostBudgetCalculator
    {
        $plan = null;
        if (null !== $included) {
            $plan = (new Subscription())
                ->setName('Plan')
                ->setLevel('PRO')
                ->setPriceMonthly('0.00')
                ->setPriceYearly('0.00')
                ->setDescription('')
                ->setCostBudgetMonthly(number_format($included, 2, '.', ''));
        }
        $subscriptions = $this->createStub(SubscriptionRepository::class);
        $subscriptions->method('findOneBy')->willReturn($plan);

        $topupRows = $this->createStub(TopupRepository::class);
        $topupRows->method('sumForUserInPeriod')->willReturn($topups);

        return $this->costBudgetCalculator($subscriptions, $topupRows, $rawCost, $reloads, new MockClock(new \DateTimeImmutable('@'.self::NOW)));
    }

    /**
     * @param array<string, mixed> $paymentDetails
     */
    private function account(string $level = 'PRO', array $paymentDetails = []): User
    {
        $user = new User();
        $user->setUserLevel($level);
        $user->setPaymentDetails($paymentDetails);

        return $user;
    }
}
