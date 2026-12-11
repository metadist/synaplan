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
 * or whose last invoice is not paid, leaves the account with no payer: it
 * can still reload by hand, and nothing is charged without a click.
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

        // A source that is named and is not Stripe is another payer, also one
        // the user entity does not know yet.
        $named = $subscription['source'] ?? null;
        if (null !== $named && '' !== $named && self::STRIPE_SOURCE !== $named) {
            return self::Other;
        }

        return null === self::stripeSubscriptionId($user) ? self::None : self::Stripe;
    }

    /**
     * The id of the Stripe subscription that pays for $user now, or null
     * when no Stripe subscription of theirs runs. A consent to automatic
     * reloads is stored with this id and counts for this subscription only.
     */
    public static function stripeSubscriptionId(User $user): ?string
    {
        // A subscription from before the source was stored reads as Stripe there.
        if (self::STRIPE_SOURCE !== $user->getSubscriptionSource()) {
            return null;
        }

        $subscription = $user->getSubscriptionData();
        $id = $subscription['stripe_subscription_id'] ?? null;
        $running = in_array($subscription['status'] ?? null, self::RUNNING, true);

        return $running && is_string($id) && '' !== $id ? $id : null;
    }
}
