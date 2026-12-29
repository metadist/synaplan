<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;
use App\Model\AccountLevel;
use App\Repository\SubscriptionRepository;
use App\Service\Billing\BillingService;
use App\Service\Iam\Partner\PartnerPaidPlan;

/**
 * Decides whether an account may reload its budget at all, before anything
 * is written or sent to the payment provider.
 *
 * An account that an app store or a partner bills never gets a Stripe
 * invoice (money rule M7). An account whose plan has no usage limit has
 * nothing a reload could add to. An account without a reload amount has
 * nothing to reload either: the seats have a default amount, and every
 * other level reloads only after the person chose one
 * ({@see ReloadLimits::amountFor()}). And a reload charges the amount the
 * person saw on the button: when the amount that applies has changed
 * since, the click is refused instead of charging another sum.
 *
 * Used by {@see ReloadCharger} for a reload and by {@see ReloadOverview}
 * for what the limit dialog offers.
 */
final readonly class ReloadAdmission
{
    public function __construct(
        private BillingService $billing,
        private SubscriptionRepository $plans,
        private ReloadSettings $settings,
        private PartnerPaidPlan $partnerPlans,
    ) {
    }

    /**
     * Passes when $user may have a reload invoice at all.
     *
     * @throws ReloadRefused when billing is off, or another payer bills the account
     */
    public function assertMayReload(User $user): void
    {
        $this->assertBillingOn();
        if ($this->billedElsewhere($user)) {
            throw ReloadRefused::payerNotStripe();
        }
    }

    /**
     * Passes when this install bills through Stripe at all. Ending a reload
     * asks only this: an account whose payer changed since may still end
     * the reload it has open.
     *
     * @throws ReloadRefused when billing is off
     */
    public function assertBillingOn(): void
    {
        if (!$this->billing->isEnabled()) {
            throw ReloadRefused::billingOff();
        }
    }

    /**
     * The whole euros a new reload of $user charges, after every check a
     * new reload has to pass.
     *
     * @param int $confirmedEur the amount the person saw and clicked on
     *
     * @throws ReloadRefused when the account may not reload, its plan has no limit, it has no reload amount, or the amount that applies is another one
     */
    public function amountOfANewReload(User $user, int $confirmedEur): int
    {
        $this->assertMayReload($user);
        if (!$this->planHasABudget($user)) {
            throw ReloadRefused::planUnlimited();
        }

        $amount = $this->settings->of($user)->amountEur;
        if (null === $amount) {
            throw ReloadRefused::amountNotSet();
        }
        if ($confirmedEur !== $amount) {
            throw ReloadRefused::amountChanged($amount);
        }

        return $amount;
    }

    /**
     * Whether the limit dialog offers this account a reload where it
     * offers the other levels a top-up: the account is on a seat, and a
     * reload would not be refused for it.
     */
    public function replacesTopup(User $user): bool
    {
        return $this->hasASeatBudget($user)
            && !$this->billedElsewhere($user)
            && null !== $this->settings->of($user)->amountEur;
    }

    /**
     * Whether $user is on a seat whose plan has a usage budget, on an
     * install that bills. Such an account is shown its budget in euros,
     * whoever bills it: an account an app store or a partner pays for has
     * the same budget and no reload.
     */
    public function hasASeatBudget(User $user): bool
    {
        return AccountLevel::isSeat($user->getRateLimitLevel())
            && $this->billing->isEnabled()
            && $this->planHasABudget($user);
    }

    /**
     * Whether an app store or a partner bills $user. A partner's customer
     * who still runs a Stripe subscription of their own is billed by Stripe
     * for it, and reloads as before. Everybody else of a paying partner buys
     * more usage with the top-up.
     */
    private function billedElsewhere(User $user): bool
    {
        $payer = ReloadPayer::of($user);

        return ReloadPayer::Other === $payer
            || (ReloadPayer::Stripe !== $payer && null !== $this->partnerPlans->managerOf($user));
    }

    /** Whether the plan of $user has a monthly usage budget. A plan without one is unlimited. */
    private function planHasABudget(User $user): bool
    {
        $plan = $this->plans->findOneBy(['level' => $user->getRateLimitLevel()]);

        return null !== $plan && (float) $plan->getCostBudgetMonthly() > 0.0;
    }
}
