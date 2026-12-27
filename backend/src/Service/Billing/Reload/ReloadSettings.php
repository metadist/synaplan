<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;

/**
 * Reads what a person chose for their reload.
 *
 * The choice is stored under `reload` in BPAYMENTDETAILS as
 * `{amount_eur, trigger_eur, max_per_period, auto, consent_at, consent_source, consent_subscription_id}`.
 * It is written by {@see ReloadSettingsChange} from the plan page. It is a
 * person's data, not configuration, so it has no environment variable; the
 * limits it is read against come from {@see ReloadLimits}.
 *
 * Read by {@see \App\Service\Billing\CostBudgetCalculator} on every budget
 * check and by {@see ReloadOverview} for the reload API.
 */
final readonly class ReloadSettings
{
    /** The key of the stored choice in BPAYMENTDETAILS. */
    public const KEY = 'reload';

    /** The key of the stored choice that holds how many automatic reloads a billing month may have. */
    public const MAX_PER_PERIOD = 'max_per_period';

    /** The key of the stored choice that holds the remaining budget at which an automatic reload starts. */
    public const TRIGGER = 'trigger_eur';

    public function __construct(
        private ReloadLimits $limits,
    ) {
    }

    /**
     * The person's reload as it applies now. The amount is the one they
     * chose, moved into the operator's limits, or the default of their
     * level until they choose. A level without a default has no amount
     * until then. `auto` is true only when all of this holds:
     * they switched it on, their consent counts ({@see consentCounts()}),
     * and the amount they chose is not under the minimum. The number of
     * automatic reloads a billing month allows is the one they chose, never
     * above the operator's ({@see ReloadLimits::perPeriodFor()}), and the
     * budget left at which one starts is the one they chose, always under
     * their amount ({@see ReloadLimits::triggerFor()}).
     */
    public function of(User $user): ReloadChoice
    {
        $stored = self::stored($user);
        $chosen = $stored['amount_eur'] ?? null;
        $consented = self::consentCounts($user, $stored);
        $amount = $this->limits->amountFor($user->getRateLimitLevel(), $chosen);

        return new ReloadChoice(
            $amount,
            true === ($stored['auto'] ?? false) && $consented && $this->limits->mayChargeWithoutAClick($chosen),
            $consented ? $stored['consent_at'] : null,
            $consented ? $stored['consent_source'] : null,
            $this->limits->perPeriodFor($stored[self::MAX_PER_PERIOD] ?? null),
            $this->limits->triggerFor($stored[self::TRIGGER] ?? null, $amount),
        );
    }

    /**
     * The choice as it is stored, unchecked.
     *
     * @return array<string, mixed>
     */
    public static function stored(User $user): array
    {
        $stored = $user->getPaymentDetails()[self::KEY] ?? null;

        return is_array($stored) ? $stored : [];
    }

    /**
     * Whether the stored consent to automatic reloads counts now. It needs
     * its time and its place, and it counts only for the Stripe
     * subscription it was given under, while that subscription may be
     * charged without a click ({@see ReloadPayer::automaticSubscriptionId()}).
     * With another payer, another subscription, none, or one whose payment
     * is not settled or failed, nobody agreed to anything that is charged
     * today.
     *
     * @param array<string, mixed> $stored the choice as {@see self::stored()} returns it
     */
    public static function consentCounts(User $user, array $stored): bool
    {
        $at = $stored['consent_at'] ?? null;
        $source = $stored['consent_source'] ?? null;
        $subscription = $stored['consent_subscription_id'] ?? null;

        return is_int($at) && $at > 0
            && is_string($source) && '' !== $source
            && is_string($subscription) && '' !== $subscription
            && ReloadPayer::automaticSubscriptionId($user) === $subscription;
    }
}
