<?php

declare(strict_types=1);

namespace App\Module\Commerce;

use App\Model\AccountLevel;
use App\Module\Contract\ConfiguredBy;
use App\Module\Contract\FeatureModuleInterface;
use App\Module\Contract\MobileClass;
use App\Module\Contract\ModuleStatus;
use App\Service\Billing\AppOnlyPlans;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\StripePriceMap;

/**
 * Stripe billing — web checkout, top-ups, billing portal and the Stripe
 * webhook.
 *
 * `isConfigured()` is `BillingService::isEnabled()` (real secret key + a
 * real price id in at least one slot), the same test `subscription_plans`
 * reports as `stripeConfigured`. `status()` names missing keys, never
 * their values. It is healthy only when the webhook secret is set, at
 * least one level that is sold has a price, and no price id sits in two
 * slots: with one id in two slots a payment cannot be mapped back to its
 * level, so nothing is sold until the slots are fixed. It is not healthy
 * either while accounts pay for the Pro plan of before and its price has
 * no slot ({@see LegacyPriceSlot}): then it names `STRIPE_PRICE_LPRO`. A
 * list of app-only plans that names no plan ({@see AppOnlyPlans}) is
 * reported too: the plan it meant is still sold on the web.
 *
 * Never listed as routes: `subscription_plans` / `subscription_status` /
 * `subscription_budget` (shared with IAP users) and `stripe_webhook` (Stripe
 * expects its own status codes). The frontend billing files are
 * store-required under the mobile policy regardless of this class.
 */
final class StripeBillingModule implements FeatureModuleInterface
{
    public const ID = 'stripe_billing';

    /** Named as missing when no level that is sold has a price: any one of their slots will do. */
    private const A_PRICE_TO_SELL = 'STRIPE_PRICE_<LEVEL>';

    public function __construct(
        private readonly BillingService $billing,
        private readonly StripePriceMap $prices,
        private readonly LegacyPriceSlot $legacySlot,
        private readonly AppOnlyPlans $appOnly,
        private readonly string $stripeSecretKey,
        private readonly string $stripeWebhookSecret,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function labelKey(): string
    {
        return 'modules.stripe_billing.label';
    }

    public function configuredBy(): ConfiguredBy
    {
        return ConfiguredBy::env(
            'STRIPE_SECRET_KEY',
            'STRIPE_WEBHOOK_SECRET',
            ...array_map(StripePriceMap::envName(...), AccountLevel::PAID),
            ...['STRIPE_PAYMENT_METHODS', 'STRIPE_AUTOMATIC_TAX'],
        );
    }

    public function isConfigured(): bool
    {
        return $this->billing->isEnabled();
    }

    public function status(): ModuleStatus
    {
        $missing = $this->missingEnvKeys();

        if (!$this->isConfigured()) {
            $message = [] === $missing
                ? 'Stripe keys are placeholders'
                : 'Missing: '.implode(', ', $missing);

            return new ModuleStatus(configured: false, healthy: false, message: $message, details: ['missing' => $missing]);
        }

        $twice = $this->slotsThatShareAPrice();
        if ([] !== $twice) {
            return new ModuleStatus(
                configured: true,
                healthy: false,
                message: 'Stripe price id used twice: '.implode(', ', $twice),
                details: ['missing' => $missing, 'priceUsedTwice' => $twice],
            );
        }

        if ($this->legacySlot->isMissing()) {
            $slot = LegacyPriceSlot::envName();
            $missing[] = $slot;

            return new ModuleStatus(
                configured: true,
                healthy: false,
                message: 'Stripe configured but missing: '.implode(', ', $missing).'. Accounts still pay for the Pro plan of before the seats; its price belongs in '.$slot.'. PRO is not sold until it is set.',
                details: ['missing' => $missing],
            );
        }

        if (!$this->appOnly->isReadable()) {
            $variable = BillingSetting::APP_ONLY_PLANS->envVar();

            return new ModuleStatus(
                configured: true,
                healthy: false,
                message: $variable.' names a plan that does not exist. That plan is still sold on the web. The plans are '.implode(', ', AccountLevel::PAID).'.',
                details: ['missing' => $missing],
            );
        }

        $healthy = [] === $missing;

        return new ModuleStatus(
            configured: true,
            healthy: $healthy,
            message: $healthy ? 'Stripe billing configured' : 'Stripe configured but missing: '.implode(', ', $missing),
            details: ['missing' => $missing],
        );
    }

    public function capabilityIds(): array
    {
        return [];
    }

    public function routeNames(): array
    {
        return [
            'subscription_checkout',
            'subscription_topup',
            'subscription_portal',
            'subscription_cancel',
            'subscription_sync',
        ];
    }

    public function serviceIds(): array
    {
        return [
            'App\Service\Billing\BillingService',
            'App\Controller\SubscriptionController',
            'App\Controller\StripeWebhookController',
            'App\Service\Billing\PremiumFeatureGate',
        ];
    }

    public function docsAnchor(): string
    {
        return 'modules/stripe-billing';
    }

    public function mobileClass(): MobileClass
    {
        return MobileClass::BackendOnly;
    }

    /**
     * What the module needs and does not have: the secret key, a price for
     * at least one level that is sold, the webhook secret.
     *
     * @return list<string>
     */
    private function missingEnvKeys(): array
    {
        $missing = [];
        if ('' === trim($this->stripeSecretKey)) {
            $missing[] = 'STRIPE_SECRET_KEY';
        }
        if (!$this->prices->hasSellablePrice()) {
            $missing[] = self::A_PRICE_TO_SELL;
        }
        if ('' === trim($this->stripeWebhookSecret)) {
            $missing[] = 'STRIPE_WEBHOOK_SECRET';
        }

        return $missing;
    }

    /**
     * The slots that hold a price id another slot holds too, by variable name.
     *
     * @return list<string>
     */
    private function slotsThatShareAPrice(): array
    {
        $slots = [];
        foreach ($this->prices->shared() as $levels) {
            foreach ($levels as $level) {
                $slots[] = StripePriceMap::envName($level);
            }
        }

        return $slots;
    }
}
