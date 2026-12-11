<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;

/**
 * Reads what a person chose for their reload.
 *
 * The choice is stored under `reload` in BPAYMENTDETAILS as
 * `{amount_eur, auto, consent_at, consent_source}`. It is written by
 * {@see ReloadSettingsChange} from the plan page. It is a person's data, not
 * configuration, so it has no environment variable; the limits it is read
 * against come from {@see ReloadLimits}.
 *
 * Read by {@see \App\Service\Billing\CostBudgetCalculator} on every budget
 * check and by {@see ReloadOverview} for the reload API.
 */
final readonly class ReloadSettings
{
    /** The key of the stored choice in BPAYMENTDETAILS. */
    public const KEY = 'reload';

    public function __construct(
        private ReloadLimits $limits,
    ) {
    }

    /**
     * The person's reload as it applies now. The amount is the level's
     * default until they choose one, and again when the stored one is no
     * longer inside the limits. `auto` is true only when all three hold:
     * they switched it on, their consent is recorded, and Stripe is their
     * payer.
     */
    public function of(User $user): ReloadChoice
    {
        $stored = $user->getPaymentDetails()[self::KEY] ?? null;
        $stored = is_array($stored) ? $stored : [];

        // Consent counts only as a pair: when it was given and where.
        $consentAt = $stored['consent_at'] ?? null;
        $consentSource = $stored['consent_source'] ?? null;
        $consented = is_int($consentAt) && $consentAt > 0 && is_string($consentSource) && '' !== $consentSource;

        return new ReloadChoice(
            $this->limits->amountFor($user->getRateLimitLevel(), $stored['amount_eur'] ?? null),
            true === ($stored['auto'] ?? false) && $consented && ReloadPayer::Stripe === ReloadPayer::of($user),
            $consented ? $consentAt : null,
            $consented ? $consentSource : null,
        );
    }
}
