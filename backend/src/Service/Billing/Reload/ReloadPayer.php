<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;

/**
 * Who pays for an account, as far as a reload is concerned.
 *
 * A reload is a Stripe invoice. An account that an app store or a partner
 * bills must never get one, so everything that is not plainly Stripe or
 * plainly nobody counts as {@see self::Other} and is refused.
 *
 * Stripe is the payer only while its subscription runs. One that has ended,
 * also one cancelled for a date that has passed while the record still says
 * it runs, or whose last invoice is not paid, leaves the account with no
 * payer: it can still reload by hand, and nothing is charged without a click.
 *
 * Two answers say which reload a Stripe account may have. A reload by hand
 * needs a running subscription ({@see self::stripeSubscriptionId()}). A
 * reload without a click needs more: the subscription's payment is settled
 * and its last payment did not fail ({@see self::automaticSubscriptionId()}).
 *
 * Read from `subscription` in BPAYMENTDETAILS by {@see ReloadSettings} and
 * {@see ReloadSettingsChange}.
 */
enum ReloadPayer: string
{
    /** The account has a running Stripe subscription: its card can be saved and charged. */
    case Stripe = 'stripe';

    /** No running subscription: a sign-up code, an administrator, or a directory gave the level, or the subscription ended. */
    case None = 'none';

    /** An app store, a partner, or a source this code does not know. */
    case Other = 'other';

    private const STRIPE_SOURCE = 'stripe';

    /**
     * The states in which a stored Stripe subscription runs. `canceling` is
     * one that ends with its paid period. `past_due`, `unpaid`, `paused`,
     * `canceled` and the incomplete states are not in the list.
     */
    private const RUNNING = ['active', 'trialing', 'canceling'];

    /**
     * The payer of $user, read from their stored subscription. Anything
     * that names a source other than Stripe is {@see self::Other}.
     */
    public static function of(User $user): self
    {
        $subscription = $user->getSubscriptionData();
        if ([] === $subscription) {
            return self::None;
        }

        if (self::namesAnotherSource($subscription)) {
            return self::Other;
        }

        return null === self::stripeSubscriptionId($user) ? self::None : self::Stripe;
    }

    /**
     * The id of the Stripe subscription that pays for $user now, or null
     * when no Stripe subscription of theirs runs. A reload by hand may be
     * charged to the card saved with it.
     */
    public static function stripeSubscriptionId(User $user): ?string
    {
        // A subscription from before the source was stored reads as Stripe there.
        // One that names a source the user entity does not know is not Stripe.
        $subscription = $user->getSubscriptionData();
        if (self::STRIPE_SOURCE !== $user->getSubscriptionSource() || self::namesAnotherSource($subscription)) {
            return null;
        }

        $id = $subscription['stripe_subscription_id'] ?? null;
        $running = in_array($subscription['status'] ?? null, self::RUNNING, true) && !self::pastItsScheduledEnd($subscription);

        return $running && is_string($id) && '' !== $id ? $id : null;
    }

    /**
     * The id of the Stripe subscription that a reload without a click may
     * be charged under, or null. It is {@see self::stripeSubscriptionId()}
     * while the subscription's payment is settled and its last payment did
     * not fail; a record from before those flags were stored has neither.
     * A consent to automatic reloads is stored with this id and counts only
     * while this is its subscription's id.
     */
    public static function automaticSubscriptionId(User $user): ?string
    {
        $subscription = $user->getSubscriptionData();
        $settled = false !== ($subscription['settled'] ?? true);
        $failed = !in_array($subscription['payment_failed'] ?? null, [null, false], true);

        return $settled && !$failed ? self::stripeSubscriptionId($user) : null;
    }

    /**
     * Whether $subscription was cancelled for a date that has passed. Until
     * the webhook of its end arrives, the record still says `active` or
     * `canceling`. The date is `cancel_at`, or the end of the paid period
     * (`subscription_end`) when the subscription is to end with it. A record
     * without a scheduled cancel has no such date: the end of its period is
     * a renewal.
     *
     * @param array<string, mixed> $subscription
     */
    private static function pastItsScheduledEnd(array $subscription): bool
    {
        $end = self::scheduledEnd($subscription);

        return null !== $end && $end <= time();
    }

    /**
     * Whether the subscription of $user, whoever sells it, is cancelled for
     * a date at or before $timestamp. The plan's monthly amount is not
     * added again after that date, so a page that names the next one asks
     * this first. An account without a subscription (a code, an
     * administrator) has no such date.
     */
    public static function subscriptionEndsBy(User $user, int $timestamp): bool
    {
        $end = self::scheduledEnd($user->getSubscriptionData());

        return null !== $end && $end <= $timestamp;
    }

    /**
     * The date $subscription was cancelled for, or null when it renews:
     * `cancel_at`, or the end of the paid period when it ends with it.
     *
     * @param array<string, mixed> $subscription
     */
    private static function scheduledEnd(array $subscription): ?int
    {
        $end = $subscription['cancel_at'] ?? null;
        if (!is_numeric($end) && true === ($subscription['cancel_at_period_end'] ?? false)) {
            $end = $subscription['subscription_end'] ?? null;
        }

        return is_numeric($end) && (int) $end > 0 ? (int) $end : null;
    }

    /**
     * Whether $subscription names a source other than Stripe, also one the
     * user entity does not know yet.
     *
     * @param array<string, mixed> $subscription
     */
    private static function namesAnotherSource(array $subscription): bool
    {
        $named = $subscription['source'] ?? null;

        return null !== $named && '' !== $named && self::STRIPE_SOURCE !== $named;
    }
}
