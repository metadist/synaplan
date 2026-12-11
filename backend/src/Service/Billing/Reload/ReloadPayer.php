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
 * Read from `subscription` in BPAYMENTDETAILS by {@see ReloadSettings} and
 * {@see ReloadSettingsChange}.
 */
enum ReloadPayer: string
{
    /** The account has a Stripe subscription: its card can be saved and charged. */
    case Stripe = 'stripe';

    /** No subscription at all: a sign-up code, an administrator, or a directory gave the level. */
    case None = 'none';

    /** An app store, a partner, or a source this code does not know. */
    case Other = 'other';

    private const STRIPE_SOURCE = 'stripe';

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

        // A subscription from before the source was stored reads as Stripe there.
        return self::STRIPE_SOURCE === $user->getSubscriptionSource() ? self::Stripe : self::None;
    }
}
