<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\User;
use App\Service\Billing\Reload\ReloadPayer;

/**
 * Whether a Stripe subscription still holds an account, so that no other
 * channel may sell it a plan. An account has one payer.
 *
 * A running subscription holds it ({@see ReloadPayer::stripeSubscriptionId()}).
 * So does one whose invoice Stripe is still collecting or that can still
 * resume: `past_due`, `unpaid`, `incomplete` and `paused`. A reload treats
 * those as no payer, because nothing may be charged without a click there;
 * a store must not sell a second subscription to them either.
 */
final class StripeSubscriptionHold
{
    /** Stripe states in which the subscription exists and can still be paid or resumed. */
    private const UNSETTLED = ['past_due', 'unpaid', 'incomplete', 'paused'];

    public static function holds(User $user): bool
    {
        if (null !== ReloadPayer::stripeSubscriptionId($user)) {
            return true;
        }
        if ('stripe' !== $user->getSubscriptionSource() || ReloadPayer::Other === ReloadPayer::of($user)) {
            return false;
        }

        $subscription = $user->getSubscriptionData();
        $id = $subscription['stripe_subscription_id'] ?? null;

        return in_array($subscription['status'] ?? null, self::UNSETTLED, true) && is_string($id) && '' !== $id;
    }
}
