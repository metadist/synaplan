<?php

declare(strict_types=1);

namespace App\Service\Referral;

use App\Entity\User;
use App\Message\TrackReferralLead;
use App\Message\TrackReferralSale;
use App\Repository\UserRepository;
use App\Service\Billing\Reload\ReloadInvoice;
use App\Service\Billing\StripeEntitlement;
use Psr\Log\LoggerInterface;
use Stripe\StripeObject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Partner referral attribution through Dub. Does nothing unless
 * `DUB_API_KEY` is set ({@see \App\Module\Commerce\ReferralAttributionModule}).
 *
 * A self-service sign-up that carries a click id marks the account as
 * referred (`BPAYMENTDETAILS.referral`) and queues the lead. Every paid
 * subscription invoice of a referred account queues one sale. Reload
 * invoices, free invoices and accounts nobody referred are never reported.
 * The queue does the talking, so a sign-up or a webhook never waits on Dub.
 *
 * Without the key, no click id is read from a request at all, so none is
 * stored, put into Stripe metadata or carried through an OAuth state.
 *
 * A lead the queue refused stays in the marker (`leadQueued: false`) and goes
 * out again before the account's next reported sale. A sale the queue refused
 * fails the Stripe webhook, so Stripe sends the event again.
 */
final readonly class ReferralTracker
{
    public const DETAIL_KEY = 'referral';
    public const PROVIDER = 'dub';

    public function __construct(
        private DubClient $dub,
        private UserRepository $users,
        private StripeEntitlement $entitlement,
        private MessageBusInterface $bus,
        private RequestStack $requests,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * A new account, or an account that pays for the first time through a
     * referral. Without an explicit click id, the current request's field or
     * cookie is read. The first referral of an account stays its referral.
     */
    public function signedUp(User $user, ?string $clickId = null): void
    {
        if (!$this->dub->isConfigured() || null === $user->getId() || self::isReferred($user)) {
            return;
        }
        $clickId = ReferralClickId::normalize($clickId) ?? $this->clickIdOfCurrentRequest();
        if (null === $clickId) {
            return;
        }

        $leadQueued = $this->queueLead($user, $clickId);
        try {
            $this->users->storePaymentDetail($user, self::DETAIL_KEY, [
                'provider' => self::PROVIDER,
                'clickId' => $clickId,
                'at' => time(),
                'leadQueued' => $leadQueued,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Referral could not be stored', ['user_id' => $user->getId(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * The click id a request carries, or null when referrals are off: then
     * nothing is read.
     */
    public function clickIdOf(Request $request): ?string
    {
        return $this->dub->isConfigured() ? ReferralClickId::fromRequest($request) : null;
    }

    /**
     * A paid invoice whose Stripe customer is an account on this install, as
     * the Stripe webhook reports it. Throws when the queue refuses the report,
     * so the webhook fails and Stripe sends the event again.
     */
    public function invoicePaidByCustomer(StripeObject $invoice): void
    {
        if (!$this->dub->isConfigured()) {
            return;
        }
        $customer = $invoice->customer ?? null;
        $customerId = $customer instanceof StripeObject ? ($customer->id ?? null) : $customer;
        if (!is_string($customerId) || '' === $customerId) {
            return;
        }

        try {
            $user = $this->users->findByStripeCustomerId($customerId);
        } catch (\Throwable $e) {
            $this->logger->error('Referral sale: account lookup failed', ['invoice_id' => $invoice->id ?? null, 'error' => $e->getMessage()]);

            return;
        }
        if ($user instanceof User) {
            $this->reportSale($user, $invoice);
        }
    }

    /**
     * A paid invoice of an account that was just created from a payment.
     * Never throws, so a refusing queue cannot undo the new account; the
     * failure is logged with the invoice id.
     */
    public function invoicePaid(User $user, ?StripeObject $invoice): void
    {
        if (!$invoice instanceof StripeObject) {
            return;
        }

        try {
            $this->reportSale($user, $invoice);
        } catch (\Throwable $e) {
            $this->logger->error('Referral sale could not be queued', ['user_id' => $user->getId(), 'invoice_id' => $invoice->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    public static function isReferred(User $user): bool
    {
        $referral = $user->getPaymentDetails()[self::DETAIL_KEY] ?? null;

        return is_array($referral) && self::PROVIDER === ($referral['provider'] ?? null);
    }

    private function reportSale(User $user, StripeObject $invoice): void
    {
        if (!$this->dub->isConfigured() || null === $user->getId() || !self::isReferred($user)) {
            return;
        }
        if (ReloadInvoice::isReload($invoice) || null === $this->entitlement->subscriptionIdOfInvoice($invoice)) {
            return;
        }
        $paid = ReloadInvoice::fromStripe($invoice);
        if (!$paid->isPaid() || '' === $paid->id || '' === $paid->currency || $paid->netCents <= 0) {
            return;
        }

        $this->requeueLead($user);
        $this->bus->dispatch(new TrackReferralSale((int) $user->getId(), $paid->id, $paid->netCents, $paid->currency));
    }

    private function queueLead(User $user, string $clickId): bool
    {
        try {
            $this->bus->dispatch(new TrackReferralLead((int) $user->getId(), $clickId));

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Referral lead could not be queued; the next paid invoice queues it again', ['user_id' => $user->getId(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Queues the lead that the queue refused at sign-up, before the sale that
     * needs it. Throws when the queue refuses it again.
     */
    private function requeueLead(User $user): void
    {
        $referral = $user->getPaymentDetails()[self::DETAIL_KEY];
        $clickId = ReferralClickId::normalize($referral['clickId'] ?? null);
        if (false !== ($referral['leadQueued'] ?? null) || null === $clickId) {
            return;
        }
        $this->bus->dispatch(new TrackReferralLead((int) $user->getId(), $clickId));
        $this->users->storePaymentDetail($user, self::DETAIL_KEY, array_merge($referral, ['leadQueued' => true]));
    }

    private function clickIdOfCurrentRequest(): ?string
    {
        $request = $this->requests->getCurrentRequest();

        return null === $request ? null : $this->clickIdOf($request);
    }
}
