<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Subscription;
use App\Model\AccountLevel;
use App\Repository\SubscriptionRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PlanAvailability;
use App\Service\Billing\StripePriceMap;
use PHPUnit\Framework\TestCase;

/**
 * Which plans a checkout may buy. The answer of {@see PlanAvailability}
 * is the one every way in asks: the plan list, the checkout of a signed-in
 * account, the register page and pay-first.
 */
final class PlanAvailabilityTest extends TestCase
{
    private const EVERY_SLOT = [
        'EDU' => 'price_test_edu',
        'CORE' => 'price_test_core',
        'PRO' => 'price_test_pro',
        'LPRO' => 'price_test_lpro',
        'TEAM' => 'price_test_team',
        'BUSINESS' => 'price_test_business',
    ];

    public function testWithEverySlotFilledEveryLevelButLegacyProIsForSale(): void
    {
        $plans = $this->plans(self::EVERY_SLOT);

        $forSale = [];
        foreach ([...AccountLevel::WITH_ANONYMOUS, 'GOLD'] as $level) {
            $forSale[$level] = $plans->isPurchasable($level);
        }

        self::assertSame(
            ['ANONYMOUS' => false, 'NEW' => false, 'EDU' => true, 'CORE' => true, 'PRO' => true, 'LPRO' => false, 'TEAM' => true, 'BUSINESS' => true, 'ADMIN' => false, 'GOLD' => false],
            $forSale,
        );
    }

    public function testLegacyProIsNeverForSaleWhateverItsRowAndItsPriceSay(): void
    {
        $active = (new Subscription())->setLevel('LPRO')->setActive(true);

        $plans = $this->plans(self::EVERY_SLOT, ['LPRO' => $active]);

        self::assertFalse($plans->isPurchasable('LPRO'));
        self::assertNull($plans->checkoutPrice('LPRO'), 'No checkout gets the price of the legacy plan');
    }

    public function testEduIsForSaleWithAPriceAndNotWithAnEmptySlot(): void
    {
        self::assertTrue($this->plans(['EDU' => 'price_test_edu'])->isPurchasable('EDU'));
        self::assertSame('price_test_edu', $this->plans(['EDU' => 'price_test_edu'])->checkoutPrice('EDU'));

        $withoutEdu = $this->plans(['EDU' => '', 'CORE' => 'price_test_core']);
        self::assertFalse($withoutEdu->isPurchasable('EDU'));
        self::assertNull($withoutEdu->checkoutPrice('EDU'));
        self::assertTrue($withoutEdu->isPurchasable('CORE'), 'Another seat with a price stays for sale');
    }

    public function testThePlaceholderOfAnEnvTemplateIsNoPrice(): void
    {
        $plans = $this->plans(['EDU' => 'price_edu_monthly', 'CORE' => 'price_xxx', 'PRO' => 'price_test_pro']);

        self::assertFalse($plans->isPurchasable('EDU'));
        self::assertFalse($plans->isPurchasable('CORE'));
        self::assertTrue($plans->isPurchasable('PRO'));
    }

    public function testNothingIsForSaleWhileBillingIsOff(): void
    {
        $plans = new PlanAvailability(new BillingService('', new StripePriceMap(self::EVERY_SLOT)), $this->rows([]), new StripePriceMap(self::EVERY_SLOT));

        self::assertFalse($plans->isPurchasable('EDU'));
        self::assertFalse($plans->isPurchasable('TEAM'));
    }

    public function testAPlanAnOperatorDeactivatedIsNotForSaleAndAPlanWithoutARowIs(): void
    {
        $hidden = (new Subscription())->setLevel('TEAM')->setActive(false);

        $plans = $this->plans(self::EVERY_SLOT, ['TEAM' => $hidden]);

        self::assertFalse($plans->isPurchasable('TEAM'));
        self::assertTrue($plans->isPurchasable('BUSINESS'));
    }

    public function testTheCodeIsMatchedAsWritten(): void
    {
        $plans = $this->plans(self::EVERY_SLOT);

        self::assertNull($plans->checkoutPrice('edu'));
        self::assertNull($plans->checkoutPrice(' EDU'));
        self::assertNull($plans->checkoutPrice(''));
    }

    public function testAPriceIdInTwoSlotsStopsEverySale(): void
    {
        $plans = $this->plans(['EDU' => 'price_test_edu', 'PRO' => 'price_test_shared', 'LPRO' => 'price_test_shared']);

        self::assertFalse($plans->isPurchasable('EDU'));
        self::assertFalse($plans->isPurchasable('PRO'));
    }

    /**
     * @param array<string, string>       $slots
     * @param array<string, Subscription> $rows  level to its plan row; a level without one has no row
     */
    private function plans(array $slots, array $rows = []): PlanAvailability
    {
        $map = new StripePriceMap($slots);

        return new PlanAvailability(new BillingService('sk_test_valid_key', $map), $this->rows($rows), $map);
    }

    /**
     * @param array<string, Subscription> $rows
     */
    private function rows(array $rows): SubscriptionRepository
    {
        $repository = $this->createStub(SubscriptionRepository::class);
        $repository->method('findByLevelAnyState')->willReturnCallback(static fn (string $level): ?Subscription => $rows[$level] ?? null);

        return $repository;
    }
}
