<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Config;
use App\Entity\Subscription;
use App\Entity\User;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\StripePriceMap;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use App\Tests\Support\CostBudgetDoubles;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What a person is charged for provider cost of 4.00 when the install says
 * nothing about the markup, when it stored one, and when it pinned one.
 *
 * The default is 2.5 percent: 4.00 is charged as 4.10. An install that ran
 * on the default of before, 10 percent, keeps it by storing 10 or by
 * setting `CONFIG_BILLING_MARKUP_PERCENT=10`; both charge 4.40.
 */
final class MarkupDefaultTest extends TestCase
{
    use CostBudgetDoubles;

    private const RAW_COST = 4.0;

    public function testWithNothingStoredTheCostIsChargedTimesOnePointZeroTwoFive(): void
    {
        $status = $this->service($this->storedRepository(null))->checkCostBudget($this->user());

        self::assertSame(2.5, $status['markup_percent']);
        self::assertSame('4.00', $status['raw_cost']);
        self::assertSame('4.10', $status['used_cost']);
    }

    public function testAStoredTenChargesTimesOnePointOne(): void
    {
        $status = $this->service($this->storedRepository('10'))->checkCostBudget($this->user());

        self::assertSame(10.0, $status['markup_percent']);
        self::assertSame('4.40', $status['used_cost']);
    }

    public function testThePinnedTenChargesTimesOnePointOneWithNothingStored(): void
    {
        $status = $this->service($this->pinnedRepository(['CONFIG_BILLING_MARKUP_PERCENT' => '10']))->checkCostBudget($this->user());

        self::assertSame(10.0, $status['markup_percent']);
        self::assertSame('4.40', $status['used_cost']);
    }

    public function testThePinIsTheVariableTheSettingNames(): void
    {
        self::assertSame('CONFIG_BILLING_MARKUP_PERCENT', BillingSetting::MARKUP_PERCENT->envVar());
        self::assertSame('2.5', BillingSetting::MARKUP_PERCENT->default());
    }

    private function storedRepository(?string $markup): ConfigRepository
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => BillingSetting::GROUP === $group && BillingSetting::MARKUP_PERCENT->value === $setting ? $markup : null
        );

        return $repository;
    }

    /**
     * The real repository over a fixed environment and no database: a
     * pinned setting is answered before any row is read.
     *
     * @param array<string, string> $env
     */
    private function pinnedRepository(array $env): ConfigRepository
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getClassMetadata')->willReturn(new ClassMetadata(Config::class));
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return new ConfigRepository($registry, new ConfigEnvOverride($env));
    }

    private function service(ConfigRepository $config): RateLimitService
    {
        $plan = (new Subscription())
            ->setName('CORE')
            ->setLevel('CORE')
            ->setPriceMonthly('30.00')
            ->setPriceYearly('0.00')
            ->setDescription('')
            ->setCostBudgetMonthly('10.00');
        $plans = $this->createStub(SubscriptionRepository::class);
        $plans->method('findOneBy')->willReturn($plan);
        $topups = $this->createStub(TopupRepository::class);
        $topups->method('sumForUserInPeriod')->willReturn(0.0);

        return new RateLimitService(
            $config,
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['CORE' => 'price_test_core'])), $this->createStub(ConfigRepository::class)),
            $this->createStub(CostCalculationService::class),
            $this->costBudgetCalculator($plans, $topups, self::RAW_COST),
        );
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('CORE');
        $user->method('getSubscriptionData')->willReturn([]);

        return $user;
    }
}
