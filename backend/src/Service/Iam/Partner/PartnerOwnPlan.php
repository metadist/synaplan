<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\User;

/**
 * The subscription an account bought itself and still holds, read from the
 * stored subscription and not from the level it currently grants: a store
 * subscription on hold or in its grace period grants nothing or little, and
 * is still the person's to recover, manage and end.
 */
final class PartnerOwnPlan
{
    /** States in which a subscription is over: nothing is charged and nothing can be resumed. */
    private const ENDED = ['canceled', 'expired', 'refunded', 'incomplete_expired'];

    private const STORES = ['apple', 'google'];

    public static function held(User $user): bool
    {
        if (null === $user->getSubscriptionSource()) {
            return false;
        }
        $status = $user->getSubscriptionData()['status'] ?? null;

        return is_string($status) && '' !== $status && !\in_array($status, self::ENDED, true);
    }

    /**
     * The store's identity of the held subscription (Apple's original
     * transaction, Google's purchase token), or null when the account holds
     * none from a store.
     */
    public static function storePurchaseId(User $user): ?string
    {
        if (!self::held($user) || !\in_array($user->getSubscriptionSource(), self::STORES, true)) {
            return null;
        }
        $subscription = $user->getSubscriptionData();
        $id = $subscription['original_transaction_id'] ?? $subscription['purchase_token'] ?? null;

        return is_string($id) && '' !== $id ? $id : null;
    }
}
