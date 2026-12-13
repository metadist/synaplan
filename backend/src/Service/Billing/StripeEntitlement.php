<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\User;
use App\Model\AccountLevel;
use App\Service\Auth\SignupAnomalyAlert;
use App\Service\Iam\LevelGrantService;
use App\Service\Iam\LevelGrantSource;
use Psr\Log\LoggerInterface;
use Stripe\Invoice;
use Stripe\StripeObject;
use Stripe\Subscription;

/**
 * Decides when a Stripe subscription entitles an account to a paid tier.
 *
 * The tier is granted only once money has settled: the subscription is
 * `active` AND its latest invoice is `paid`. Stripe reports a subscription as
 * `active` the moment a mandate is accepted, which for delayed-notification
 * methods (SEPA Direct Debit, Bacs, ACH) is 1–14 working days before the money
 * arrives — and before it can bounce. On 2026-10-24 that window was used to
 * open several hundred paid accounts on fake IBANs within minutes.
 *
 * Every write of a Stripe grant goes through {@see apply()}: the webhook
 * handlers (subscription.created / updated, invoice.payment_succeeded) and
 * the on-demand sync endpoint. {@see revokeStripe()} is the only way a
 * cancellation takes that grant back. The account's level is then the
 * highest grant that remains, so an administrator's higher grant and an
 * ADMIN account stay where they are.
 */
final readonly class StripeEntitlement
{
    public const LEVEL_FREE = AccountLevel::FREE;

    /**
     * The key of the subscription record that keeps when the subscription
     * first began. `subscription_start` is the start of the running period
     * and moves forward with every renewal; this one does not.
     */
    public const FIRST_START_KEY = 'subscription_first_start';

    public function __construct(
        private SignupAnomalyAlert $anomalyAlert,
        private LoggerInterface $logger,
        private string $stripePricePro,
        private string $stripePriceTeam,
        private string $stripePriceBusiness,
        private LevelGrantService $levelGrants,
    ) {
    }

    /** @return array<string, string> level ⇒ Stripe price id */
    public function prices(): array
    {
        return [
            'PRO' => $this->stripePricePro,
            'TEAM' => $this->stripePriceTeam,
            'BUSINESS' => $this->stripePriceBusiness,
        ];
    }

    public function levelForPrice(?string $priceId): string
    {
        if (null === $priceId || '' === $priceId) {
            return self::LEVEL_FREE;
        }

        foreach ($this->prices() as $level => $configuredPrice) {
            if ('' !== $configuredPrice && $configuredPrice === $priceId) {
                return $level;
            }
        }

        return self::LEVEL_FREE;
    }

    /**
     * Has the money for this subscription actually arrived?
     *
     * A trial is the operator's explicit decision to grant access before
     * payment, so it counts. Everything else needs an `active` subscription
     * whose latest invoice Stripe marks as paid — an `open` invoice with a
     * `processing` payment (the SEPA case) does not.
     */
    public function isSettled(StripeObject $subscription, ?StripeObject $invoice): bool
    {
        $status = (string) ($subscription->status ?? '');
        if ('trialing' === $status) {
            return true;
        }
        if ('active' !== $status || null === $invoice) {
            return false;
        }

        return 'paid' === (string) ($invoice->status ?? '') || true === ($invoice->paid ?? false);
    }

    /**
     * The subscription's latest invoice, fetched from Stripe unless the event
     * already carried it expanded. Null when there is none or Stripe cannot be
     * reached — which reads as "not settled", so an outage can only delay a
     * grant, never produce one.
     */
    public function latestInvoice(StripeObject $subscription): ?StripeObject
    {
        $latest = $subscription->latest_invoice ?? null;
        if ($latest instanceof StripeObject) {
            return $latest;
        }
        if (!is_string($latest) || '' === $latest) {
            return null;
        }

        try {
            return Invoice::retrieve($latest);
        } catch (\Throwable $e) {
            throw new StripeLookupFailed('Stripe entitlement: latest invoice could not be fetched', 0, $e);
        }
    }

    /**
     * The invoice that proves whether the subscription's current price is paid.
     *
     * Always the subscription's latest invoice, never an older paid invoice
     * that happens to share the subscription id. A plan upgrade leaves the
     * latest invoice `open` while a previous period's invoice is `paid`;
     * treating that older invoice as proof would unlock the unpaid upgrade.
     * Fetching the latest invoice throws {@see StripeLookupFailed} so the
     * webhook is retried instead of acknowledged.
     */
    public function proofInvoice(StripeObject $subscription, StripeObject $eventInvoice): ?StripeObject
    {
        $latest = $subscription->latest_invoice ?? null;
        $latestId = $latest instanceof StripeObject ? ($latest->id ?? null) : $latest;
        if (!is_string($latestId) || '' === $latestId) {
            return null;
        }

        $eventId = $eventInvoice->id ?? null;
        if ($latestId === $eventId) {
            return $eventInvoice;
        }
        if ($latest instanceof StripeObject) {
            return $latest;
        }

        return $this->latestInvoice($subscription);
    }

    /**
     * The highest-tier subscription whose payment has settled, with the
     * invoice that proves it. Null when none of them has.
     *
     * @param iterable<StripeObject> $subscriptions
     *
     * @return array{0: StripeObject, 1: ?StripeObject}|null
     */
    public function highestSettled(iterable $subscriptions): ?array
    {
        $best = null;
        $bestRank = -1;
        foreach ($subscriptions as $subscription) {
            $invoice = $this->latestInvoice($subscription);
            if (!$this->isSettled($subscription, $invoice)) {
                continue;
            }
            $firstItem = $subscription->items->data[0] ?? null;
            $level = $this->levelForPrice($firstItem instanceof StripeObject ? ($firstItem->price->id ?? null) : null);
            // A price this install does not sell maps to the free level and never wins.
            $rank = AccountLevel::isPaid($level) ? AccountLevel::rank($level) : -1;
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $best = [$subscription, $invoice];
            }
        }

        return $best;
    }

    /**
     * The id of the subscription an invoice belongs to, or null for one-off
     * invoices — without an API call, so callers can decide locally whether
     * the invoice concerns the account's current subscription. Handles both
     * the classic `invoice.subscription` field and the
     * `invoice.parent.subscription_details.subscription` shape of newer
     * Stripe API versions.
     */
    public function subscriptionIdOfInvoice(StripeObject $invoice): ?string
    {
        $ref = $invoice->subscription ?? null;
        if (null === $ref) {
            $parent = $invoice->parent ?? null;
            $ref = $parent instanceof StripeObject ? ($parent->subscription_details->subscription ?? null) : null;
        }
        if ($ref instanceof StripeObject) {
            $ref = $ref->id ?? null;
        }

        return is_string($ref) && '' !== $ref ? $ref : null;
    }

    /** The subscription an invoice belongs to, or null for one-off invoices. */
    public function subscriptionOfInvoice(StripeObject $invoice): ?StripeObject
    {
        $ref = $invoice->subscription ?? null;
        if (null === $ref) {
            $parent = $invoice->parent ?? null;
            $ref = $parent instanceof StripeObject ? ($parent->subscription_details->subscription ?? null) : null;
        }
        if ($ref instanceof StripeObject) {
            return $ref;
        }
        if (!is_string($ref) || '' === $ref) {
            return null;
        }

        try {
            return Subscription::retrieve($ref);
        } catch (\Throwable $e) {
            throw new StripeLookupFailed('Stripe entitlement: subscription of invoice could not be fetched', 0, $e);
        }
    }

    /**
     * Record the subscription on the account and grant the tier when settled.
     *
     * Returns whether the tier is in force. The caller flushes.
     */
    public function apply(User $user, StripeObject $subscription, ?StripeObject $invoice): bool
    {
        return $this->applyWith($user, $subscription, $invoice, static function (User $user, \Closure $record): void {
            $details = $user->getPaymentDetails();
            $details['subscription'] = $record($details['subscription'] ?? null);
            $user->setPaymentDetails($details);
        });
    }

    /**
     * {@see apply()}, with the record of the subscription stored by $write.
     * $write gets the account and a function that turns the stored record
     * into the new one. A webhook stores only that key, as the database
     * holds it ({@see \App\Controller\StripeWebhookController}).
     *
     * @param \Closure(User, \Closure(mixed): array<string, mixed>): void $write
     */
    public function applyWith(User $user, StripeObject $subscription, ?StripeObject $invoice, \Closure $write): bool
    {
        $firstItem = $subscription->items->data[0] ?? null;
        $level = $this->levelForPrice($firstItem instanceof StripeObject ? ($firstItem->price->id ?? null) : null);
        $settled = $this->isSettled($subscription, $invoice);

        // Materialize legacy grants while the previous subscription record is
        // still intact, so an update to `canceled` does not turn a billing tier
        // into an administrator grant on the subsequent `revokeStripe()`.
        $this->levelGrants->reconstruct($user);

        $write($user, static function (mixed $previous) use ($subscription, $firstItem, $level, $settled): array {
            $previous = is_array($previous) ? $previous : [];
            $sameSubscription = ($previous['stripe_subscription_id'] ?? null) === ($subscription->id ?? null);
            $kept = $sameSubscription ? $previous : [];
            $periodStart = $firstItem instanceof StripeObject ? ($firstItem['current_period_start'] ?? null) : null;

            return array_merge($kept, [
                'source' => BillingService::SOURCE_STRIPE,
                'stripe_subscription_id' => $subscription->id,
                'status' => $subscription->status ?? null,
                'subscription_start' => $periodStart,
                self::FIRST_START_KEY => self::firstStart($subscription, $kept, $periodStart),
                'subscription_end' => $firstItem instanceof StripeObject ? ($firstItem['current_period_end'] ?? null) : null,
                'plan' => $level,
                'settled' => $settled,
            ]);
        });

        if (!$settled || !AccountLevel::isPaid($level)) {
            $this->logger->info('Stripe entitlement withheld: payment not settled', [
                'user_id' => $user->getId(),
                'subscription_id' => $subscription->id ?? null,
                'subscription_status' => $subscription->status ?? null,
                'invoice_status' => null !== $invoice ? ($invoice->status ?? null) : null,
                'plan' => $level,
            ]);

            return false;
        }

        // A sign-up that chose this plan waited as pending_payment; the
        // settled invoice is what makes the account usable.
        if ($user->isPendingPayment()) {
            $user->setAccountStatus(User::ACCOUNT_STATUS_ACTIVE);
            $this->logger->info('Pending-payment account activated by settled invoice', [
                'user_id' => $user->getId(),
                'subscription_id' => $subscription->id ?? null,
            ]);
        }

        $before = $user->getUserLevel();
        $this->levelGrants->replace($user, LevelGrantSource::STRIPE, $level, $subscription->id, null);
        if ($user->getUserLevel() === $before) {
            return true;
        }

        $this->logger->info('Stripe entitlement granted', [
            'user_id' => $user->getId(),
            'subscription_id' => $subscription->id ?? null,
            'level' => $user->getUserLevel(),
        ]);
        $this->anomalyAlert->paidTierGranted($user, $level);

        return true;
    }

    /**
     * When the subscription first began (Unix seconds): Stripe's
     * `start_date`, else the earliest start the record of this subscription
     * has kept, else the start of its running period. A renewal moves only
     * the period start, so this stays where it is.
     *
     * @param array<string, mixed> $kept the stored record of the same subscription; empty for another one
     */
    private static function firstStart(StripeObject $subscription, array $kept, mixed $periodStart): ?int
    {
        $startDate = $subscription['start_date'] ?? null;
        if (is_numeric($startDate)) {
            return (int) $startDate;
        }
        $known = array_map(intval(...), array_filter(
            [$kept[self::FIRST_START_KEY] ?? null, $kept['subscription_start'] ?? null, $periodStart],
            is_numeric(...),
        ));

        return [] === $known ? null : min($known);
    }

    /**
     * Take back the Stripe grant and recompute. Call this while the stored
     * subscription still says active, so an account that never had grants is
     * reconstructed as Stripe-owned and the cancellation actually lands.
     */
    public function revokeStripe(User $user): void
    {
        $this->levelGrants->remove($user, LevelGrantSource::STRIPE);
    }
}
