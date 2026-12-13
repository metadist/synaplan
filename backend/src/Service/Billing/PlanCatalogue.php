<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Subscription;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Model\ModelClass;
use App\Repository\SubscriptionRepository;
use App\Service\Billing\Reload\ReloadPayer;
use App\Service\Client\ClientContext;
use App\Service\Iap\IapPlatform;
use App\Service\Iap\IapPricingService;

/**
 * The plans a person can buy on this install, as the plan page, the
 * paywall, the register page and the app read them
 * (`GET /api/v1/subscription/plans`).
 *
 * Each channel lists what it can sell. The app (its `Synaplan Mobile`
 * User-Agent token, {@see ClientContext}) lists the plans that have a store
 * product. Every other caller lists the plans that have a Stripe price
 * ({@see PlanAvailability}). A plan whose row an operator deactivated is in
 * neither list. So a seat without a price is not shown on the web, the
 * seats are not shown in the app while they have no store product, and
 * Legacy Pro is shown only in the app: the store product "Pro" grants it,
 * and no Stripe checkout may buy it.
 *
 * An account has one payer. The app offers nothing to a signed-in account
 * that Stripe or a partner bills ({@see ReloadPayer}); a guest, an account
 * nobody bills, and an account a store bills get the store's plans.
 *
 * The User-Agent picks the list a client is shown, never what may be
 * bought: the Stripe checkout and the store receipt check keep their own
 * rules, so a client that sends another User-Agent only sees another list.
 *
 * Name, price, currency and the budget a plan includes each billing month
 * come from the plan row in BSUBSCRIPTIONS. The reference values below are
 * the fallback for an install whose rows do not exist yet; a plan without
 * a row reports no included budget. The feature lines are an English
 * fallback for a client that has no copy of its own for a plan. They never
 * state an amount: what a plan includes is set on its row and can change
 * without a release, so a client shows the `includedBudget` it is sent.
 *
 * Which models a plan reaches is the seat rule's answer
 * ({@see SeatModelPolicy::classesFor()}), sent as `modelClasses`. It is
 * null while the rule does not act, and then a plan card says nothing
 * about models.
 *
 * @phpstan-type PlanEntry array{id: string, name: string, seat: bool, stripePriceId: ?string, iapProductId: ?string, price: float, appPrice: float, currency: string, interval: string, includedBudget: ?float, modelClasses: ?list<string>, features: list<string>}
 */
final readonly class PlanCatalogue
{
    /**
     * The reference price a month and the fallback feature lines of each
     * plan, lowest level first.
     *
     * @var array<string, array{price: float, features: list<string>}>
     */
    private const REFERENCE = [
        'EDU' => [
            'price' => 10.0,
            'features' => [
                'Usage included every month',
                'API Access',
            ],
        ],
        'CORE' => [
            'price' => 30.0,
            'features' => [
                'Everything in EDU',
                'More usage included every month than EDU',
                'API Access',
            ],
        ],
        'PRO' => [
            'price' => 50.0,
            'features' => [
                'Everything in CORE',
                'More usage included every month than CORE',
                'API Access',
            ],
        ],
        // The Pro plan of before the seats, which the store product "Pro" still sells.
        'LPRO' => [
            'price' => 19.95,
            'features' => [
                '15× more usage than the free plan',
                'Advanced AI Models',
                'Priority Support',
                'API Access',
            ],
        ],
        'TEAM' => [
            'price' => 49.95,
            'features' => [
                'Advanced AI Models',
                'Priority Support',
                'API Access',
                '40× more usage than the free plan',
                'Team Collaboration',
                'Custom Prompts',
            ],
        ],
        'BUSINESS' => [
            'price' => 99.95,
            'features' => [
                'Everything in Team',
                '80× more usage than the free plan',
                'White-label Widgets',
                'Dedicated Support',
                'SLA Guarantee',
            ],
        ],
    ];

    public function __construct(
        private SubscriptionRepository $subscriptions,
        private PlanAvailability $availability,
        private BillingService $billing,
        private IapPricingService $storeProducts,
        private SeatModelPolicy $seatModels,
    ) {
    }

    /**
     * The body of the plans endpoint for the channel a request comes from:
     * the plans that channel can sell, and whether each of the two channels
     * is set up at all.
     *
     * @param ClientContext $client  the caller, as its User-Agent names it
     * @param User|null     $account the signed-in account; null for a guest
     *
     * @return array{plans: list<PlanEntry>, stripeConfigured: bool, iapConfigured: bool}
     */
    public function response(ClientContext $client, ?User $account): array
    {
        $inApp = $client->isMobileApp;
        $plans = [];
        // One entry per plan that is active and that this channel can sell.
        if (!$inApp || self::storeMaySellTo($account)) {
            foreach (self::REFERENCE as $level => $reference) {
                $plan = $this->plan($level, $reference, $inApp);
                if (null !== $plan) {
                    $plans[] = $plan;
                }
            }
        }

        return [
            'plans' => $plans,
            'stripeConfigured' => $this->billing->isEnabled(),
            'iapConfigured' => $this->storeProducts->isConfigured(),
        ];
    }

    /**
     * One plan as a channel lists it, or null when an operator deactivated
     * its row or the channel cannot sell it: the app buys a store product,
     * the web a Stripe price.
     *
     * @param array{price: float, features: list<string>} $reference
     *
     * @return PlanEntry|null
     */
    private function plan(string $level, array $reference, bool $inApp): ?array
    {
        $row = $this->subscriptions->findByLevelAnyState($level);
        if ($row instanceof Subscription && !$row->isActive()) {
            return null;
        }
        $stripePrice = $this->availability->checkoutPrice($level);
        $storeProduct = $this->storeProducts->productIdForTier($level);
        if (null === ($inApp ? $storeProduct : $stripePrice)) {
            return null;
        }

        $price = $row instanceof Subscription ? (float) $row->getPriceMonthly() : $reference['price'];
        $classes = $this->seatModels->classesFor($level);

        return [
            'id' => $level,
            'name' => $row instanceof Subscription ? $row->getName() : AccountLevel::displayName($level),
            // Whether the plan is a seat, so a client keeps no list of the seats.
            'seat' => AccountLevel::isSeat($level),
            'stripePriceId' => $stripePrice,
            'iapProductId' => $storeProduct,
            'price' => $price,
            // What the app shows until the store's own price is loaded. The web never shows it.
            'appPrice' => $this->storeProducts->appPriceForTier($level, $price),
            'currency' => $row instanceof Subscription ? $row->getCurrency() : 'EUR',
            'interval' => 'month',
            // What the plan includes each billing month; 0 is "no limit". Unknown without a row.
            'includedBudget' => $row instanceof Subscription ? (float) $row->getCostBudgetMonthly() : null,
            // The model classes the level reaches, cheapest first; null while the seat rule does not act.
            'modelClasses' => null === $classes ? null : array_map(static fn (ModelClass $class): string => $class->value, $classes),
            'features' => $reference['features'],
        ];
    }

    /**
     * Whether the app may offer $account a store plan. An account has one
     * payer, as {@see ReloadPayer} reads it: one that Stripe or a partner
     * bills is offered nothing. A guest, an account nobody bills, and one an
     * app store bills are offered the store's plans. A Stripe subscription
     * whose invoice is still open counts as Stripe here
     * ({@see StripeSubscriptionHold}).
     */
    private static function storeMaySellTo(?User $account): bool
    {
        if (!$account instanceof User) {
            return true;
        }
        if (StripeSubscriptionHold::holds($account)) {
            return false;
        }

        return match (ReloadPayer::of($account)) {
            ReloadPayer::None => true,
            ReloadPayer::Stripe => false,
            // An app store or a partner: only an app store's own buyer is offered its plans.
            ReloadPayer::Other => null !== IapPlatform::tryFromSource($account->getSubscriptionSource()),
        };
    }
}
