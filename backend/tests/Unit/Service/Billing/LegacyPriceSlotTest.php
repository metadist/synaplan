<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Repository\UserLevelGrantRepository;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\StripePriceMap;
use PHPUnit\Framework\TestCase;

/**
 * Money rule M1: the price of the Pro plan of before the seats gives Legacy
 * Pro, also on an install that updated and left that price in the PRO slot.
 *
 * The state the class names is: the LPRO slot is empty and at least one
 * account holds a Stripe grant of Legacy Pro. These tests hold the state
 * itself. What follows from it is held where it happens: PRO is not sold
 * ({@see PlanAvailabilityTest}), the billing module names the variable
 * ({@see \App\Tests\Unit\Module\Commerce\CommerceAndChannelModulesTest}),
 * and the renewal keeps Legacy Pro
 * ({@see \App\Tests\Integration\Stripe\StripeEntitlementPriceMapTest}).
 */
final class LegacyPriceSlotTest extends TestCase
{
    /** An install that updated and left its variables as they were: the old Pro price is still in the PRO slot. */
    private const UNCHANGED = ['PRO' => 'price_test_old_pro', 'TEAM' => 'price_test_team'];

    public function testTheSlotIsMissingWhileItIsEmptyAndSomebodyPaysForLegacyPro(): void
    {
        self::assertTrue($this->slot(self::UNCHANGED, paidFor: true)->isMissing());
    }

    public function testAnEmptySlotIsNotMissingWhenNobodyPaysForLegacyPro(): void
    {
        self::assertFalse($this->slot(self::UNCHANGED, paidFor: false)->isMissing(), 'An install that never sold Pro leaves the slot empty');
    }

    public function testAFilledSlotIsNeverMissing(): void
    {
        $moved = ['LPRO' => 'price_test_old_pro', 'PRO' => 'price_test_pro'];

        self::assertFalse($this->slot($moved, paidFor: true)->isMissing());
    }

    public function testThePlaceholderOfAnEnvTemplateLeavesTheSlotEmpty(): void
    {
        self::assertTrue($this->slot(['LPRO' => 'price_lpro_monthly'] + self::UNCHANGED, paidFor: true)->isMissing());
        self::assertTrue($this->slot(['LPRO' => 'price_xxx'] + self::UNCHANGED, paidFor: true)->isMissing());
    }

    /** An operator who moves the value of the PRO slot may move the placeholder of an older template. */
    public function testThePlaceholderOfAnotherSlotLeavesTheSlotEmptyToo(): void
    {
        foreach (['price_pro_monthly', 'price_pro', 'price_team_monthly'] as $copied) {
            self::assertTrue($this->slot(['LPRO' => $copied] + self::UNCHANGED, paidFor: true)->isMissing(), $copied);
            self::assertNull(new StripePriceMap(['LPRO' => $copied])->priceOf('LPRO'), $copied);
        }
        self::assertSame([], new StripePriceMap(['TEAM' => 'price_edu_monthly', 'BUSINESS' => 'price_core'])->all(), 'no slot sells a placeholder');
    }

    public function testOnlyProIsKeptFromSale(): void
    {
        $slot = $this->slot(self::UNCHANGED, paidFor: true);

        self::assertTrue($slot->blocksSaleOf('PRO'));
        foreach (['EDU', 'CORE', 'TEAM', 'BUSINESS', 'LPRO', 'pro'] as $other) {
            self::assertFalse($slot->blocksSaleOf($other), $other);
        }
        self::assertFalse($this->slot(self::UNCHANGED, paidFor: false)->blocksSaleOf('PRO'), 'Outside the state PRO is sold');
    }

    /**
     * A payment may be one on the old price when the slots read it as PRO
     * and the LPRO slot is empty. The account decides the rest, so this
     * answer needs no query.
     */
    public function testOnlyAPaymentReadAsProWithAnEmptySlotMayBeOnTheOldPrice(): void
    {
        $grants = $this->createMock(UserLevelGrantRepository::class);
        $grants->expects(self::never())->method('anyHolds');

        $empty = new LegacyPriceSlot(new StripePriceMap(self::UNCHANGED), $grants);
        self::assertTrue($empty->mayBeTheOldPrice('PRO'));
        self::assertFalse($empty->mayBeTheOldPrice('TEAM'));
        self::assertFalse($empty->mayBeTheOldPrice('NEW'));

        $filled = new LegacyPriceSlot(new StripePriceMap(['LPRO' => 'price_test_old_pro', 'PRO' => 'price_test_pro']), $grants);
        self::assertFalse($filled->mayBeTheOldPrice('PRO'));
    }

    /** An install whose slot is filled pays no query, and neither does a question about another plan. */
    public function testTheAccountsAreAskedForOnlyWhenTheSlotIsEmptyAndTheAnswerIsNeeded(): void
    {
        $grants = $this->createMock(UserLevelGrantRepository::class);
        $grants->expects(self::never())->method('anyHolds');

        $filled = new LegacyPriceSlot(new StripePriceMap(['LPRO' => 'price_test_old_pro', 'PRO' => 'price_test_pro']), $grants);
        self::assertFalse($filled->isMissing());
        self::assertFalse($filled->blocksSaleOf('PRO'));

        $empty = new LegacyPriceSlot(new StripePriceMap(self::UNCHANGED), $grants);
        self::assertFalse($empty->blocksSaleOf('EDU'));
    }

    public function testTheQuestionIsAStripeGrantOfLegacyPro(): void
    {
        $grants = $this->createMock(UserLevelGrantRepository::class);
        $grants->expects(self::once())->method('anyHolds')->with('stripe', 'LPRO')->willReturn(true);

        self::assertTrue((new LegacyPriceSlot(new StripePriceMap(self::UNCHANGED), $grants))->isMissing());
    }

    public function testTheVariableIsTheSlotOfLegacyPro(): void
    {
        self::assertSame('STRIPE_PRICE_LPRO', LegacyPriceSlot::envName());
    }

    /**
     * @param array<string, string> $slots level to what its price slot holds
     */
    private function slot(array $slots, bool $paidFor): LegacyPriceSlot
    {
        $grants = $this->createStub(UserLevelGrantRepository::class);
        $grants->method('anyHolds')->willReturn($paidFor);

        return new LegacyPriceSlot(new StripePriceMap($slots), $grants);
    }
}
