<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Model\AccountLevel;
use App\Repository\UserLevelGrantRepository;
use App\Service\Iam\LevelGrantSource;

/**
 * The price slot of Legacy Pro, and the one state in which it is wrong.
 *
 * The subscribers of the Pro plan of before the seats pay on a price that
 * belongs in `STRIPE_PRICE_LPRO`. An install that updates and leaves its
 * variables as they were still has that price in `STRIPE_PRICE_PRO`, where
 * it now means the PRO seat. Read by the slots alone, the next renewal
 * would move those subscribers to PRO, and the seat would be sold at the
 * old price.
 *
 * The state: the LPRO slot is empty (or holds a template placeholder) and
 * at least one account holds a Stripe grant of Legacy Pro. While it lasts
 * - PRO is not for sale ({@see PlanAvailability}),
 * - the billing module is not healthy and names the variable
 *   ({@see \App\Module\Commerce\StripeBillingModule}),
 * - a payment the slots read as PRO, for an account whose Stripe grant is
 *   Legacy Pro, keeps Legacy Pro ({@see StripeEntitlement::levelFor()}).
 *
 * Outside the state nothing changes: with the slot filled, or with no
 * account on Legacy Pro through Stripe, the slots decide alone. The query
 * runs only when the slot is empty and the answer is needed, so an install
 * whose slot is filled pays nothing. An account that predates the grants
 * counts from its first payment event on, which writes its grants.
 */
final readonly class LegacyPriceSlot
{
    /** The seat that took the code the Pro plan had: its slot is where the old price is left behind. */
    private const SEAT_WITH_THE_OLD_CODE = 'PRO';

    public function __construct(
        private StripePriceMap $prices,
        private UserLevelGrantRepository $grants,
    ) {
    }

    /** The variable the price of the Pro plan of before the seats belongs in. */
    public static function envName(): string
    {
        return StripePriceMap::envName(AccountLevel::LEGACY_PRO);
    }

    /**
     * True while the slot is empty and somebody still pays for Legacy Pro
     * through Stripe. The accounts are only asked for when the slot is
     * empty.
     */
    public function isMissing(): bool
    {
        return $this->isEmpty() && $this->grants->anyHolds(LevelGrantSource::STRIPE, AccountLevel::LEGACY_PRO);
    }

    /** True when this plan must not be sold now: PRO, while the slot is missing. */
    public function blocksSaleOf(string $plan): bool
    {
        return self::SEAT_WITH_THE_OLD_CODE === $plan && $this->isMissing();
    }

    /**
     * True when a payment the slots read as this level may be one on the
     * old price: the level is PRO and the slot is empty. Whether it is one
     * depends on the account, which the caller asks.
     */
    public function mayBeTheOldPrice(string $level): bool
    {
        return self::SEAT_WITH_THE_OLD_CODE === $level && $this->isEmpty();
    }

    private function isEmpty(): bool
    {
        return null === $this->prices->priceOf(AccountLevel::LEGACY_PRO);
    }
}
