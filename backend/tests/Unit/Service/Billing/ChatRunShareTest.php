<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Subscription;
use App\Entity\User;
use App\Model\ReloadTotals;
use App\Repository\ConfigRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\StripePriceMap;
use App\Service\Chat\Loop\ChatRunCostLimit;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use App\Tests\Support\CostBudgetDoubles;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * One long chat answer may spend a share of the monthly budget
 * ({@see ChatRunCostLimit}). The budget it takes the share of includes the
 * reload credit, so a person who reloaded gets a larger share per answer
 * without any change in that class.
 */
final class ChatRunShareTest extends TestCase
{
    use CostBudgetDoubles;

    /** 2026-12-11 12:00:00 UTC. */
    private const NOW = 1_796_990_400;

    public function testAnIncludedBudgetOfThreeWithACreditOfTenGivesARunCapOfOneThirtyAtTenPercent(): void
    {
        $limit = $this->runLimit(included: '3.00', reloads: new ReloadTotals('10.00', self::NOW - 3600, null));

        $summary = $limit->summary(new User());

        self::assertSame(10, $summary['percent']);
        self::assertSame('13.00', $summary['monthlyBudget']);
        self::assertSame('1.30', $summary['perRun']);
        self::assertSame(1_300_000, $limit->allowance(new User())->runCapMicro);
    }

    public function testWithoutCreditTheShareIsOfTheIncludedBudgetAlone(): void
    {
        self::assertSame('0.30', $this->runLimit(included: '3.00', reloads: null)->summary(new User())['perRun']);
    }

    public function testAPlanWithoutABudgetHasNoRunCapWhateverCreditItHolds(): void
    {
        $summary = $this->runLimit(included: '0.00', reloads: new ReloadTotals('10.00', self::NOW - 3600, null))->summary(new User());

        self::assertNull($summary['monthlyBudget']);
        self::assertNull($summary['perRun']);
    }

    private function runLimit(string $included, ?ReloadTotals $reloads): ChatRunCostLimit
    {
        $plan = (new Subscription())
            ->setName('Plan')
            ->setLevel('PRO')
            ->setPriceMonthly('0.00')
            ->setPriceYearly('0.00')
            ->setDescription('')
            ->setCostBudgetMonthly($included);
        $subscriptions = $this->createStub(SubscriptionRepository::class);
        $subscriptions->method('findOneBy')->willReturn($plan);
        $topups = $this->createStub(TopupRepository::class);
        $topups->method('sumForUserInPeriod')->willReturn(0.0);

        // No stored share and no stored markup: the defaults of 10 % apply to both.
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn(null);

        $rateLimits = new RateLimitService(
            $config,
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_test_pro'])), $this->createStub(ConfigRepository::class)),
            $this->createStub(CostCalculationService::class),
            $this->costBudgetCalculator($subscriptions, $topups, 0.0, $reloads, new MockClock(new \DateTimeImmutable('@'.self::NOW))),
        );

        return new ChatRunCostLimit($config, $rateLimits);
    }
}
