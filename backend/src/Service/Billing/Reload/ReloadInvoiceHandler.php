<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\BillingReload;
use App\Repository\BillingReloadRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Stripe\StripeObject;

/**
 * What a Stripe event about a reload invoice does.
 *
 * {@see \App\Service\Billing\StripeWebhookRouter} sends every invoice
 * event here whose invoice carries `metadata.type = reload`, before the
 * subscription handlers see it. A reload invoice moves the reload it names
 * and nothing else. It never changes the account's level, and it neither
 * sets nor clears `subscription.payment_failed`: that flag says the
 * subscription itself is unpaid, and a declined reload is not that.
 *
 * Paid is credit, through {@see ReloadCredit}, which is safe to call for
 * the same invoice any number of times. That holds for a reload that was
 * given up too: the money arrived, so it is credited. The other events only
 * move a reload that is still open; a paid reload never moves back.
 */
final readonly class ReloadInvoiceHandler
{
    /** Stored when Stripe reports a failed payment and the charge itself gave no reason. */
    public const PAYMENT_FAILED = 'payment_failed';

    public function __construct(
        private ReloadCredit $credit,
        private BillingReloadRepository $reloads,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Applies one event. True when the event was acted on, or needed no
     * action because the reload already is where the event puts it. False
     * for an event type that means nothing to a reload, and for an invoice
     * that names no reload of that account.
     */
    public function handle(string $eventType, StripeObject $object): bool
    {
        $invoice = ReloadInvoice::fromStripe($object);
        if ('invoice.paid' === $eventType || 'invoice.payment_succeeded' === $eventType) {
            return $this->credit->settle($invoice);
        }
        if (!in_array($eventType, ['invoice.payment_failed', 'invoice.payment_action_required', 'invoice.voided'], true)) {
            return false;
        }

        $reload = $this->reloadOf($invoice);
        if (null === $reload) {
            $this->logger->warning('Stripe event for a reload invoice that names no reload of that account', ['type' => $eventType, 'invoice_id' => $invoice->id]);

            return false;
        }
        $id = (int) $reload->getId();
        $now = $this->clock->now()->getTimestamp();
        match ($eventType) {
            'invoice.payment_failed' => $this->reloads->noteFailedAttempt($id, self::PAYMENT_FAILED, $now),
            'invoice.payment_action_required' => $this->reloads->markActionRequired($id, $invoice->hostedUrl, $now),
            // A voided invoice can never be paid: the reload ends and the slot is free.
            default => $this->reloads->markVoid($id, $now),
        };
        $this->logger->info('Stripe event for a reload invoice', ['type' => $eventType, 'reload_id' => $id, 'invoice_id' => $invoice->id]);

        return true;
    }

    /**
     * The reload an invoice names, when the row belongs to the account in
     * the metadata and holds this invoice or none yet.
     */
    private function reloadOf(ReloadInvoice $invoice): ?BillingReload
    {
        if (null === $invoice->reloadId || null === $invoice->userId) {
            return null;
        }
        $reload = $this->reloads->byId($invoice->reloadId);
        if (null === $reload || $reload->getUserId() !== $invoice->userId) {
            return null;
        }
        $held = $reload->getStripeInvoiceId();

        return null === $held || $held === $invoice->id ? $reload : null;
    }
}
