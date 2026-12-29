<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;
use App\Model\ReloadStatus;
use App\Repository\BillingReloadRepository;
use App\Service\Billing\BillingMonth;
use App\Service\Billing\PremiumFeatureGate;
use Psr\Clock\ClockInterface;

/**
 * Everything the plan page shows about a person's reload, as the body of
 * `GET /api/v1/subscription/reload` ({@see \App\DTO\ReloadSettingsView}).
 *
 * Puts together the person's choice ({@see ReloadSettings}), the reload that
 * is open in BBILLING_RELOADS, and the operator's switches
 * ({@see ReloadLimits}), and says whether the limit dialog offers this
 * account a reload ({@see ReloadAdmission}). Called by
 * {@see \App\Controller\ReloadController}.
 * Makes no Stripe call: the saved payment method is not known here yet and
 * is reported as null.
 */
final readonly class ReloadOverview
{
    /**
     * A subscription's paid period and the billing month end within the
     * same day, not in the same second.
     */
    private const END_SLACK_SECONDS = 86_400;

    public function __construct(
        private ReloadSettings $settings,
        private ReloadLimits $limits,
        private BillingReloadRepository $reloads,
        private BillingMonth $billingMonth,
        private PremiumFeatureGate $gate,
        private ReloadAdmission $admission,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The reload settings and state of $user. Amounts are whole euros
     * excluding tax; times are Unix seconds.
     *
     * @return array{amount_eur: int|null, auto: bool, consent_at: int|null, consent_source: string|null, state: string, reload_id: int|null, reload_amount_eur: int|null, last_error_code: string|null, hosted_invoice_url: string|null, payment_method: null, reloads_this_period: int, cap: int, trigger_eur: float, auto_available: bool, payer: string, replaces_topup: bool, seat_budget: bool, plan_renews: bool, limits: array{min_eur: int, max_eur: int, trigger_eur: float, max_per_period: int}}
     */
    public function for(User $user): array
    {
        $userId = (int) $user->getId();
        $choice = $this->settings->of($user);
        $open = $this->reloads->openFor($userId);
        [$monthStart, $monthEnd] = $this->billingMonth->containing($user, $this->clock->now()->getTimestamp());
        [$min, $max] = $this->limits->range();

        return [
            'amount_eur' => $choice->amountEur,
            'auto' => $choice->auto,
            'consent_at' => $choice->consentAt,
            'consent_source' => $choice->consentSource,
            'state' => $open?->getStatus()->value ?? ReloadStatus::NO_RELOAD,
            'reload_id' => $open?->getId(),
            // What the open reload charges was fixed when it was started.
            'reload_amount_eur' => null === $open ? null : (int) round((float) $open->getAmount()),
            'last_error_code' => $open?->getErrorCode(),
            'hosted_invoice_url' => $open?->getHostedUrl(),
            'payment_method' => null,
            'reloads_this_period' => $this->reloads->countAutomaticInPeriod($userId, $monthStart, $monthEnd),
            // The person's own number, never above the operator's.
            'cap' => $choice->maxPerPeriod,
            // The person's own line, always under their amount.
            'trigger_eur' => $choice->triggerEur,
            // The operator's switch and the budget gate both have to be on,
            // and a billing month has to allow one, before any account is
            // reloaded without a click.
            'auto_available' => $this->limits->startsAutomaticReloads() && $this->gate->isCostBudgetEnforced(),
            'payer' => ReloadPayer::of($user)->value,
            // A seat reloads where the other levels buy a top-up.
            'replaces_topup' => $this->admission->replacesTopup($user),
            // A seat sees its budget in euros also where somebody else bills it.
            'seat_budget' => $this->admission->hasASeatBudget($user),
            // A subscription that ends with this billing month gets no new amount after it.
            'plan_renews' => !ReloadPayer::subscriptionEndsBy($user, $monthEnd + self::END_SLACK_SECONDS),
            'limits' => ['min_eur' => $min, 'max_eur' => $max, 'trigger_eur' => $this->limits->triggerEur(), 'max_per_period' => $this->limits->maxPerPeriod()],
        ];
    }
}
