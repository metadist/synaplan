<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The usage markup is read by {@see RateLimitService::getMarkupPercent()},
 * which is older than the list of billing settings and reads its row itself.
 * It must still follow the environment pin, and its default must stay the
 * default the list names.
 */
final class MarkupFromEnvTest extends TestCase
{
    public function testThePinnedMarkupIsUsedWithoutReadingTheStoredRow(): void
    {
        $service = $this->service($this->pinnedRepository([BillingSetting::MARKUP_PERCENT->envVar() => '5']));

        self::assertSame(5.0, $service->getMarkupPercent());
    }

    public function testWithoutAPinTheStoredMarkupApplies(): void
    {
        self::assertSame(10.0, $this->service($this->storedRepository('10'))->getMarkupPercent());
        self::assertSame(4.0, $this->service($this->storedRepository('4'))->getMarkupPercent());
    }

    public function testTheListNamesTheSameDefaultAsTheReader(): void
    {
        $service = $this->service($this->storedRepository(null));

        self::assertSame((float) BillingSetting::MARKUP_PERCENT->default(), $service->getMarkupPercent());
    }

    /**
     * The real repository over a fixed environment. Its entity manager is a
     * mock that may be asked for the unit of work once, at construction: a
     * pinned setting must not reach the database.
     *
     * @param array<string, string> $env
     */
    private function pinnedRepository(array $env): ConfigRepository
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::atMost(1))->method('getUnitOfWork');
        $manager->method('getClassMetadata')->willReturn(new ClassMetadata(Config::class));

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return new ConfigRepository($registry, new ConfigEnvOverride($env));
    }

    private function storedRepository(?string $markup): ConfigRepository
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => BillingSetting::GROUP === $group && BillingSetting::MARKUP_PERCENT->value === $setting ? $markup : null
        );

        return $repository;
    }

    private function service(ConfigRepository $configRepository): RateLimitService
    {
        return new RateLimitService(
            $configRepository,
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', 'price_test_pro'), $this->createStub(ConfigRepository::class)),
            $this->createStub(CostCalculationService::class),
            $this->createStub(SubscriptionRepository::class),
            $this->createStub(TopupRepository::class),
        );
    }
}
