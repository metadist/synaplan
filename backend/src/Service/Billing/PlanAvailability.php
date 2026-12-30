<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Subscription;
use App\Model\AccountLevel;
use App\Repository\SubscriptionRepository;

/**
 * Whether a plan is for sale right now, and at which Stripe price. One rule
 * for every way in: the plan list, the checkout of a signed-in account, the
 * register page and pay-first.
 *
 * A plan is for sale when all of this holds: billing is on, the level is
 * one a checkout may buy ({@see AccountLevel::SELLABLE}, so never Legacy
 * Pro), it is not kept for the mobile app ({@see AppOnlyPlans}), its price
 * slot holds a price, no price id sits in two slots, and an operator has
 * not deactivated its row in BSUBSCRIPTIONS. A level without a row is for
 * sale.
 *
 * PRO has one more condition. While accounts still pay for the Pro plan of
 * before and its price has no slot of its own, the price in the PRO slot
 * may be that old one, so PRO is not sold ({@see LegacyPriceSlot}).
 */
final readonly class PlanAvailability
{
    public function __construct(
        private BillingService $billing,
        private SubscriptionRepository $subscriptions,
        private StripePriceMap $prices,
        private LegacyPriceSlot $legacySlot,
        private AppOnlyPlans $appOnly,
    ) {
    }

    public function isPurchasable(string $plan): bool
    {
        return null !== $this->checkoutPrice($plan);
    }

    /**
     * The Stripe price a checkout of this plan uses, or null when the plan
     * is not for sale. The code is matched as written: `pro` is not a plan.
     */
    public function checkoutPrice(string $plan): ?string
    {
        if (!$this->billing->isEnabled() || !in_array($plan, AccountLevel::SELLABLE, true)) {
            return null;
        }
        // One id in two slots: no payment could be mapped back to its level, so nothing is sold.
        if ([] !== $this->prices->shared()) {
            return null;
        }
        $price = $this->prices->priceOf($plan);
        if (null === $price) {
            return null;
        }
        if ($this->appOnly->contains($plan)) {
            return null;
        }
        // The price in the PRO slot may still be the one of the Pro plan of before: PRO is not sold until that has a slot.
        if ($this->legacySlot->blocksSaleOf($plan)) {
            return null;
        }

        $row = $this->subscriptions->findByLevelAnyState($plan);

        return !$row instanceof Subscription || $row->isActive() ? $price : null;
    }
}
