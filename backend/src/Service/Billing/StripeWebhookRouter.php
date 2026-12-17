<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Service\Billing\Reload\ReloadInvoice;
use App\Service\Billing\Reload\ReloadInvoiceHandler;
use App\Service\Referral\ReferralTracker;
use Psr\Log\LoggerInterface;
use Stripe\StripeObject;

/**
 * Decides which Stripe events are not the subscription handlers' business.
 *
 * {@see \App\Controller\StripeWebhookController} asks this class first,
 * with one call. An event it takes never reaches the handlers in the
 * controller. It skips the objects of another app on the same Stripe
 * account ({@see ForeignStripeObject}), and it takes the invoice events of a
 * budget reload: an invoice with `metadata.type = reload` goes to
 * {@see ReloadInvoiceHandler}. Every other event is left to the
 * controller, which handles it as before.
 *
 * After the controller handled an event, {@see afterHandled()} passes a paid
 * invoice on to the referral attribution, which reports the subscription
 * invoices of referred accounts and ignores everything else.
 */
final readonly class StripeWebhookRouter
{
    public function __construct(
        private ReloadInvoiceHandler $reloadInvoices,
        private ReferralTracker $referrals,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Handles an event that belongs to a handler outside the controller.
     * Null when the event is not taken here. Otherwise whether the handler
     * acted on it, which is what the controller logs.
     */
    public function route(string $eventType, mixed $object): ?bool
    {
        $foreign = $object instanceof StripeObject ? ForeignStripeObject::sourceOf($object) : null;
        if (null !== $foreign) {
            $this->logger->info('Stripe event of another app on the shared account skipped', [
                'type' => $eventType,
                'source' => $foreign,
            ]);

            return true;
        }

        if (!str_starts_with($eventType, 'invoice.') || !$object instanceof StripeObject || !ReloadInvoice::isReload($object)) {
            return null;
        }

        return $this->reloadInvoices->handle($eventType, $object);
    }

    /**
     * Called once the controller handled an event without an error. Throws
     * when the queue refuses a referral sale: the controller then answers
     * with an error and Stripe sends the event again, which the handlers
     * above apply the same way twice.
     */
    public function afterHandled(string $eventType, mixed $object): void
    {
        if ('invoice.payment_succeeded' === $eventType && $object instanceof StripeObject && null === ForeignStripeObject::sourceOf($object)) {
            $this->referrals->invoicePaidByCustomer($object);
        }
    }
}
