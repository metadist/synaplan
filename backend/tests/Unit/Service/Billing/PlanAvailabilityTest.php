<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Subscription;
use App\Model\AccountLevel;
use App\Repository\SubscriptionRepository;
use App\Repository\UserLevelGrantRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\PlanAvailability;
use App\Service\Billing\StripePriceMap;
use App\Tests\Support\BillingSettingsDoubles;
use PHPUnit\Framework\TestCase;

/**
 * Which plans a checkout may buy. The answer of {@see PlanAvailability}
 * is the one every way in asks: the plan list, the checkout of a signed-in
 * account, the register page and pay-first.
 *
 * Money rule M1 is held here from the selling side: Legacy Pro is never
 * for sale, and PRO is not for sale while its slot may still hold the
 * price of the Pro plan of before.
 */
final class PlanAvailabilityTest extends TestCase
{
    use BillingSettingsDoubles;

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
        $map = new StripePriceMap(self::EVERY_SLOT);
        $plans = new PlanAvailability(new BillingService('', $map), $this->rows([]), $map, $this->legacySlot($map, false), $this->appOnlyPlans());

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

    /** Price filled, row active: the setting alone keeps the checkout from selling the plan. */
    public function testAPlanKeptForTheAppHasNoCheckoutPriceThoughItsSlotAndItsRowSaySo(): void
    {
        $rows = ['TEAM' => (new Subscription())->setLevel('TEAM')->setActive(true)];

        $plans = $this->plans(self::EVERY_SLOT, $rows, appOnly: 'TEAM,BUSINESS');

        foreach (['TEAM', 'BUSINESS'] as $kept) {
            self::assertFalse($plans->isPurchasable($kept));
            self::assertNull($plans->checkoutPrice($kept));
        }
        foreach (['EDU', 'CORE', 'PRO'] as $other) {
            self::assertTrue($plans->isPurchasable($other), $other.' is not affected');
        }
    }

    /** The people who bought the plan on the web keep it at their next renewal. */
    public function testTheSlotOfAPlanKeptForTheAppStillMapsARenewalToItsLevel(): void
    {
        $map = new StripePriceMap(self::EVERY_SLOT);
        $plans = new PlanAvailability(new BillingService('sk_test_valid_key', $map), $this->rows([]), $map, $this->legacySlot($map, false), $this->appOnlyPlans('TEAM'));

        self::assertNull($plans->checkoutPrice('TEAM'));
        self::assertSame('TEAM', $map->levelOf('price_test_team'));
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
     * An install that updated and left its variables as they were has the
     * price of the Pro plan of before in the PRO slot and nothing in the
     * LPRO slot. While an account still pays for Legacy Pro through Stripe,
     * a checkout of PRO would sell the new seat at the old price, and the
     * payment could not be told from a renewal of the old plan. So PRO is
     * not sold until the old price has its own slot. The other plans are.
     */
    public function testProIsNotForSaleWhileTheOldProPriceHasNoSlotOfItsOwn(): void
    {
        $unchanged = array_diff_key(self::EVERY_SLOT, ['LPRO' => true]);

        $plans = $this->plans($unchanged, legacyProIsPaidFor: true);

        self::assertFalse($plans->isPurchasable('PRO'));
        self::assertNull($plans->checkoutPrice('PRO'));
        foreach (['EDU', 'CORE', 'TEAM', 'BUSINESS'] as $other) {
            self::assertTrue($plans->isPurchasable($other), $other.' is not affected');
        }
        self::assertFalse(
            $this->plans(['LPRO' => 'price_lpro_monthly'] + $unchanged, legacyProIsPaidFor: true)->isPurchasable('PRO'),
            'The placeholder of an env template leaves the slot empty',
        );
    }

    public function testProIsForSaleAgainOnceTheOldPriceHasItsSlot(): void
    {
        $plans = $this->plans(self::EVERY_SLOT, legacyProIsPaidFor: true);

        self::assertSame('price_test_pro', $plans->checkoutPrice('PRO'));
    }

    public function testProIsForSaleWithAnEmptyLegacySlotWhenNobodyPaysForLegacyPro(): void
    {
        $neverSoldPro = array_diff_key(self::EVERY_SLOT, ['LPRO' => true]);

        $plans = $this->plans($neverSoldPro, legacyProIsPaidFor: false);

        self::assertSame('price_test_pro', $plans->checkoutPrice('PRO'));
    }

    /**
     * @param array<string, string>       $slots
     * @param array<string, Subscription> $rows  level to its plan row; a level without one has no row
     */
    private function plans(array $slots, array $rows = [], bool $legacyProIsPaidFor = false, string $appOnly = ''): PlanAvailability
    {
        $map = new StripePriceMap($slots);

        return new PlanAvailability(new BillingService('sk_test_valid_key', $map), $this->rows($rows), $map, $this->legacySlot($map, $legacyProIsPaidFor), $this->appOnlyPlans($appOnly));
    }

    /** The slot of Legacy Pro, on an install where an account pays for Legacy Pro through Stripe or where none does. */
    private function legacySlot(StripePriceMap $map, bool $legacyProIsPaidFor): LegacyPriceSlot
    {
        $grants = $this->createStub(UserLevelGrantRepository::class);
        $grants->method('anyHolds')->willReturn($legacyProIsPaidFor);

        return new LegacyPriceSlot($map, $grants);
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
