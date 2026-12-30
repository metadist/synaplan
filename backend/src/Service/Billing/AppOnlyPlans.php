<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Model\AccountLevel;

/**
 * The plans an operator sells in the mobile app only
 * ({@see BillingSetting::APP_ONLY_PLANS}).
 *
 * Such a plan has no Stripe checkout: {@see PlanAvailability} gives no
 * price for it, so no web page lists it and no request can buy it. Its
 * price slot stays filled, because the slot also maps the renewals of the
 * people who bought the plan on the web back to their level
 * ({@see StripePriceMap}). The app lists it as before, by its store product.
 *
 * The value is a list of level codes, separated by commas, semicolons or
 * spaces, upper and lower case the same. `NONE` alone names no plan: an
 * empty variable does not pin, so this is how the environment overrules a
 * stored list. A code that is no paid level withholds nothing. The codes
 * beside it still count, and the billing module reports itself unhealthy
 * ({@see isReadable()}), so a misspelled plan does not go unnoticed.
 */
final readonly class AppOnlyPlans
{
    private const NO_PLAN = 'NONE';

    public function __construct(private BillingSettings $settings)
    {
    }

    public function contains(string $level): bool
    {
        return in_array($level, AccountLevel::PAID, true) && in_array($level, $this->codes(), true);
    }

    /** False when the value names something that is no paid level. */
    public function isReadable(): bool
    {
        $codes = $this->codes();

        return [self::NO_PLAN] === $codes || [] === array_diff($codes, AccountLevel::PAID);
    }

    /**
     * @return list<string>
     */
    private function codes(): array
    {
        $codes = preg_split('/[\s,;]+/', strtoupper($this->settings->string(BillingSetting::APP_ONLY_PLANS)), -1, \PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(false === $codes ? [] : $codes));
    }
}
