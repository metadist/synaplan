<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\BillingReload;
use App\Model\ReloadStatus;
use App\Repository\BillingReloadRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns a paid reload invoice into credit, once.
 *
 * This is the only place a reload becomes paid. Every way a payment is
 * learned of ends here: the answer to the charge ({@see ReloadCharger}), a
 * retry that finds the invoice paid, and Stripe's event
 * ({@see ReloadInvoiceHandler}). Whichever comes first writes the credit,
 * and the others find it written.
 *
 * Nothing is credited unless the invoice is paid, says in its metadata
 * that it is a reload of this install, and names a row that belongs to the
 * same account and holds no other invoice. One statement moves the row to
 * paid ({@see BillingReloadRepository::markPaid()}), and the database lets
 * one invoice pay one row, so two calls at the same moment are one credit
 * (money rule M3).
 *
 * The credit is the invoice total without tax (money rule M5), and never
 * more than the reload was started with.
 */
final readonly class ReloadCredit
{
    public function __construct(
        private BillingReloadRepository $reloads,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Credits the reload $invoice pays. True when that reload is paid by
     * this invoice afterwards, whether this call wrote it or an earlier one
     * did. False when nothing may be credited; the reason is logged.
     */
    public function settle(ReloadInvoice $invoice): bool
    {
        if (null === $invoice->reloadId || null === $invoice->userId || !$invoice->isPaid()) {
            return false;
        }
        $reload = $this->reloads->byId($invoice->reloadId);
        if (null === $reload || $reload->getUserId() !== $invoice->userId) {
            return $this->refuse($invoice, 'it names no reload of that account');
        }
        if (ReloadStatus::Paid === $reload->getStatus() && $reload->getStripeInvoiceId() === $invoice->id) {
            return true;
        }
        if (!$reload->isOpen()) {
            return $this->refuse($invoice, 'its reload is closed, paid by another invoice or given up; the payment has to be refunded by hand');
        }
        if (ReloadInvoice::CURRENCY !== $invoice->currency || $invoice->netCents <= 0) {
            return $this->refuse($invoice, 'it holds no amount in euros');
        }

        // Never more than was asked for, and never the tax.
        $cents = min($invoice->netCents, (int) round((float) $reload->getAmount() * 100));
        $credit = number_format($cents / 100, 2, '.', '');
        if ($this->reloads->markPaid($invoice->reloadId, $invoice->id, $this->clock->now()->getTimestamp(), $credit)) {
            $this->logger->info('Reload credited', ['user_id' => $invoice->userId, 'reload_id' => $invoice->reloadId, 'invoice_id' => $invoice->id, 'credit_eur' => $credit]);

            return true;
        }

        // Another request credited it in the meantime, or the row holds another invoice.
        $now = $this->reloads->byId($invoice->reloadId);
        if ($now instanceof BillingReload && ReloadStatus::Paid === $now->getStatus() && $now->getStripeInvoiceId() === $invoice->id) {
            return true;
        }

        return $this->refuse($invoice, 'its reload holds another invoice');
    }

    /** Logs a paid reload invoice that is not credited. Somebody paid, so a person has to look at it. */
    private function refuse(ReloadInvoice $invoice, string $why): false
    {
        $this->logger->critical('A paid reload invoice was not credited: '.$why, [
            'invoice_id' => $invoice->id,
            'user_id' => $invoice->userId,
            'reload_id' => $invoice->reloadId,
        ]);

        return false;
    }
}
