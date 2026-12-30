<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Subscription;
use App\Entity\User;
use App\Model\AccountLevel;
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
 * neither list. A plan the operator keeps for the app ({@see AppOnlyPlans})
 * is in the app's list only. So a seat without a price is not shown on the web, the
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
 * Which frontier models a plan reaches is the seat rule's answer
 * ({@see PlanFrontierModels}), sent as `frontierModels`. Every plan
 * reaches the models of the other services. It is null while the rule
 * does not act, and then a plan card says nothing about models.
 *
 * @phpstan-type PlanEntry array{id: string, name: string, seat: bool, stripePriceId: ?string, iapProductId: ?string, price: float, appPrice: float, currency: string, interval: string, includedBudget: ?float, frontierModels: ?list<string>, features: list<string>}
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
        private PlanFrontierModels $frontierModels,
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
        $plans = [];
        foreach ($this->offers($client, $account) as $level => $offer) {
            $plans[] = $this->plan($level, $offer);
        }

        return [
            'plans' => $plans,
            'stripeConfigured' => $this->billing->isEnabled(),
            'iapConfigured' => $this->storeProducts->isConfigured(),
        ];
    }

    /**
     * The ids of the plans {@see response()} lists for the same caller,
     * lowest level first, without building their entries: what a page that
     * links to the plans may offer.
     *
     * @return list<string>
     */
    public function planIds(ClientContext $client, ?User $account): array
    {
        return array_keys($this->offers($client, $account));
    }

    /**
     * The plans the caller's channel can sell to the account, lowest level
     * first, each with its row and the price or product it is bought with.
     *
     * @return array<string, array{row: ?Subscription, stripePrice: ?string, storeProduct: ?string}>
     */
    private function offers(ClientContext $client, ?User $account): array
    {
        $inApp = $client->isMobileApp;
        if ($inApp && !self::storeMaySellTo($account)) {
            return [];
        }
        $offers = [];
        foreach (array_keys(self::REFERENCE) as $level) {
            $offer = $this->offer($level, $inApp);
            if (null !== $offer) {
                $offers[$level] = $offer;
            }
        }

        return $offers;
    }

    /**
     * A plan as a channel can sell it, or null when an operator deactivated
     * its row or the channel cannot sell it: the app buys a store product,
     * the web a Stripe price.
     *
     * @return array{row: ?Subscription, stripePrice: ?string, storeProduct: ?string}|null
     */
    private function offer(string $level, bool $inApp): ?array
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

        return ['row' => $row, 'stripePrice' => $stripePrice, 'storeProduct' => $storeProduct];
    }

    /**
     * One plan as a channel lists it.
     *
     * @param array{row: ?Subscription, stripePrice: ?string, storeProduct: ?string} $offer
     *
     * @return PlanEntry
     */
    private function plan(string $level, array $offer): array
    {
        $row = $offer['row'];
        $reference = self::REFERENCE[$level];
        $price = $row instanceof Subscription ? (float) $row->getPriceMonthly() : $reference['price'];

        return [
            'id' => $level,
            'name' => $row instanceof Subscription ? $row->getName() : AccountLevel::displayName($level),
            // Whether the plan is a seat, so a client keeps no list of the seats.
            'seat' => AccountLevel::isSeat($level),
            'stripePriceId' => $offer['stripePrice'],
            'iapProductId' => $offer['storeProduct'],
            'price' => $price,
            // What the app shows until the store's own price is loaded. The web never shows it.
            'appPrice' => $this->storeProducts->appPriceForTier($level, $price),
            'currency' => $row instanceof Subscription ? $row->getCurrency() : 'EUR',
            'interval' => 'month',
            // What the plan includes each billing month; 0 is "no limit". Unknown without a row.
            'includedBudget' => $row instanceof Subscription ? (float) $row->getCostBudgetMonthly() : null,
            // The frontier models the level reaches, newest of each family first; null while the seat rule does not act.
            'frontierModels' => $this->frontierModels->namesFor($level),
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
