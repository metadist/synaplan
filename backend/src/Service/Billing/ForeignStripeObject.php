<?php

declare(strict_types=1);

namespace App\Service\Billing;

use Stripe\StripeObject;

/**
 * Tells whether a Stripe object belongs to another app on the same Stripe
 * account.
 *
 * SISmass (app.sismass.de) sells its own Abo on Synaplan's Stripe account. It
 * marks its Checkout Sessions and subscriptions with `metadata.source`, and
 * an invoice carries its subscription's metadata under
 * `subscription_details` (`parent.subscription_details` from API version
 * 2025-03-31 on). Synaplan never sets `source` on its own objects. Without
 * this check the webhook would link such a customer to a Synaplan account
 * with the same e-mail address and overwrite that account's Stripe customer
 * and subscription record.
 */
final class ForeignStripeObject
{
    /**
     * The apps that share the Stripe account, by the `source` they set.
     *
     * @var list<string>
     */
    public const SOURCES = ['sismass'];

    /** The app the object belongs to, or null when it is Synaplan's own. */
    public static function sourceOf(StripeObject $object): ?string
    {
        $candidates = [
            $object->metadata ?? null,
            $object->subscription_details->metadata ?? null,
            $object->parent->subscription_details->metadata ?? null,
        ];
        foreach ($candidates as $metadata) {
            if (!$metadata instanceof StripeObject) {
                continue;
            }
            $source = $metadata['source'] ?? null;
            if (\is_string($source) && \in_array($source, self::SOURCES, true)) {
                return $source;
            }
        }

        return null;
    }
}
