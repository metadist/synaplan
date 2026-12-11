<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\StripePriceMap;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use App\Tests\Support\CostBudgetDoubles;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests the markup + top-up logic in {@see RateLimitService::checkCostBudget()}:
 *  - users are billed provider cost + markup (default 2.5%),
 *  - period top-ups raise the budget of a tier that has one,
 *  - the markup can push a user over budget that raw cost alone would not.
 */
class RateLimitServiceCostBudgetTest extends TestCase
{
    use CostBudgetDoubles;

    private function makeUser(string $level = 'PRO'): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn($level);
        $user->method('getSubscriptionData')->willReturn([]); // calendar-month period

        return $user;
    }

    private function makeService(
        ?string $markupValue,
        float $tierBudget,
        float $rawCost,
        float $topups,
    ): RateLimitService {
        $config = $this->createMock(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(
            fn (int $owner, string $group, string $setting): ?string => RateLimitService::MARKUP_CONFIG_SETTING === $setting ? $markupValue : null
        );

        $subscription = (new Subscription())
            ->setName('Pro')
            ->setLevel('PRO')
            ->setPriceMonthly('19.95')
            ->setPriceYearly('199.00')
            ->setDescription('')
            ->setCostBudgetMonthly(number_format($tierBudget, 2, '.', ''));

        $subscriptionRepository = $this->createMock(SubscriptionRepository::class);
        $subscriptionRepository->method('findOneBy')->willReturn($tierBudget > 0 ? $subscription : null);

        $topupRepository = $this->createMock(TopupRepository::class);
        $topupRepository->method('sumForUserInPeriod')->willReturn($topups);

        return new RateLimitService(
            $config,
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_1RealProId'])), $this->createStub(ConfigRepository::class)),
            $this->createMock(CostCalculationService::class),
            $this->costBudgetCalculator($subscriptionRepository, $topupRepository, $rawCost),
        );
    }

    public function testDefaultMarkupIsAppliedToChargedCost(): void
    {
        // raw 4.00 × 1.025 = 4.10 charged; budget 10 → allowed.
        $service = $this->makeService(null, 10.0, 4.0, 0.0);
        $result = $service->checkCostBudget($this->makeUser());

        $this->assertSame('4.10', $result['used_cost']);
        $this->assertSame('4.00', $result['raw_cost']);
        $this->assertSame(2.5, $result['markup_percent']);
        $this->assertSame('10.00', $result['budget']);
        $this->assertTrue($result['allowed']);
    }

    public function testMarkupCanPushUserOverBudget(): void
    {
        // raw 9.90 is under the 10.00 budget, but 9.90 × 1.025 = 10.1475 is over.
        $service = $this->makeService(null, 10.0, 9.9, 0.0);
        $result = $service->checkCostBudget($this->makeUser());

        $this->assertSame('10.15', $result['used_cost']);
        $this->assertFalse($result['allowed']);
    }

    public function testTopupsRaiseTheBudget(): void
    {
        // base 10 + 100 top-up = 110 budget; raw 40 × 1.025 = 41 charged → allowed.
        $service = $this->makeService(null, 10.0, 40.0, 100.0);
        $result = $service->checkCostBudget($this->makeUser());

        $this->assertSame('110.00', $result['budget']);
        $this->assertSame('100.00', $result['topups']);
        $this->assertSame('41.00', $result['used_cost']);
        $this->assertSame('69.00', $result['remaining']);
        $this->assertTrue($result['allowed']);
    }

    public function testCustomMarkupPercentFromConfig(): void
    {
        // 20% markup → raw 5.00 × 1.20 = 6.00 charged.
        $service = $this->makeService('20', 10.0, 5.0, 0.0);
        $result = $service->checkCostBudget($this->makeUser());

        $this->assertSame(20.0, $result['markup_percent']);
        $this->assertSame('6.00', $result['used_cost']);
    }

    public function testNoTierBudgetAndNoTopupsIsUnlimited(): void
    {
        $service = $this->makeService(null, 0.0, 4.0, 0.0);
        $result = $service->checkCostBudget($this->makeUser('NEW'));

        $this->assertTrue($result['allowed']);
        $this->assertSame('0.00', $result['budget']);
        // Markup still reflected in the reported charged cost.
        $this->assertSame('4.10', $result['used_cost']);
    }

    public function testATopupDoesNotLimitATierWithoutABudget(): void
    {
        // No tier budget means no limit. A 100 top-up does not turn it into a budget of 100.
        $service = $this->makeService(null, 0.0, 200.0, 100.0);
        $result = $service->checkCostBudget($this->makeUser('NEW'));

        $this->assertSame('0.00', $result['budget']);
        $this->assertSame('100.00', $result['topups']);
        // raw 200 × 1.025 = 205 charged, over the top-up, and still allowed.
        $this->assertTrue($result['allowed']);
    }
}
