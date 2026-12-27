<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\BillingReload;
use App\Model\ReloadStatus;
use App\Repository\BillingReloadRepository;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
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
 * Money that arrived is credited, also for a reload that was given up. A
 * reload is given up when Stripe did not answer, and the call may have been
 * carried out all the same: the customer's balance paid the invoice when it
 * was finalized, or the person paid it on its page before it was voided.
 * The row of such a reload is void and holds this invoice or none. It
 * becomes paid here, once, like an open one. It holds no open slot, so a
 * reload the person started in the meantime stays as it is, and two
 * payments are two credits.
 *
 * The credit is the invoice total without tax (money rule M5), and never
 * more than the reload was started with. The call that writes it says so
 * once ({@see ReloadCredited}), and the receipt is sent from there.
 *
 * A paid invoice that is the reload's own and holds nothing to credit ends
 * that reload ({@see NOT_CREDITED}). A paid invoice can never be voided, so
 * the reload would otherwise keep the account's one open slot for good.
 * Reported again, that invoice still holds nothing to credit.
 */
final readonly class ReloadCredit
{
    /** Stored on a reload that ended because its paid invoice gave no credit. */
    public const NOT_CREDITED = 'paid_not_credited';

    public function __construct(
        private BillingReloadRepository $reloads,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ?EventDispatcherInterface $events = null,
    ) {
    }

    /**
     * Credits the reload $invoice pays. True when that reload is paid by
     * this invoice afterwards, whether this call wrote it or an earlier one
     * did. False when nothing may be credited; the reason is logged. When
     * the invoice is the reload's own and holds no amount in euros, an open
     * reload is ended as well.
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
        $held = $reload->getStripeInvoiceId();
        if (ReloadStatus::Paid === $reload->getStatus() && $held === $invoice->id) {
            return true;
        }
        if (ReloadStatus::Paid === $reload->getStatus()) {
            return $this->refuse($invoice, 'its reload is paid by another invoice');
        }
        // An open reload, or one that was given up: either is credited by its own invoice only.
        if (null !== $held && $held !== $invoice->id) {
            return $this->refuse($invoice, 'its reload holds another invoice');
        }
        $now = $this->clock->now()->getTimestamp();
        if (ReloadInvoice::CURRENCY !== $invoice->currency || $invoice->netCents <= 0) {
            // Nothing in it can become credit, and it can never be paid again. A reload that is closed stays as it is.
            $this->reloads->markUncredited($invoice->reloadId, $invoice->id, self::NOT_CREDITED, $now);

            return $this->refuse($invoice, 'it holds no amount in euros; its reload ends without credit');
        }

        // Never more than was asked for, and never the tax.
        $cents = min($invoice->netCents, (int) round((float) $reload->getAmount() * 100));
        $credit = number_format($cents / 100, 2, '.', '');
        if ($this->reloads->markPaid($invoice->reloadId, $invoice->id, $now, $credit)) {
            $context = ['user_id' => $invoice->userId, 'reload_id' => $invoice->reloadId, 'invoice_id' => $invoice->id, 'credit_eur' => $credit];
            if ($reload->isOpen()) {
                $this->logger->info('Reload credited', $context);
            } else {
                $this->logger->warning('Reload credited after it was given up: its invoice was paid all the same', $context);
            }
            $this->announce($invoice->reloadId, $invoice->userId);

            return true;
        }

        // Another request credited it in the meantime, the row holds another invoice, or the invoice paid another reload.
        $after = $this->reloads->byId($invoice->reloadId);
        if ($after instanceof BillingReload && ReloadStatus::Paid === $after->getStatus() && $after->getStripeInvoiceId() === $invoice->id) {
            return true;
        }

        return $this->refuse($invoice, 'its reload holds another invoice, or the invoice paid another reload');
    }

    /**
     * Tells the listeners that this reload became credit: the receipt goes
     * out from there. Only the call that wrote the credit gets here, so it
     * is said once per reload. What a listener does can never undo the
     * credit: a failure is logged and nothing else.
     */
    private function announce(int $reloadId, int $userId): void
    {
        try {
            $this->events?->dispatch(new ReloadCredited($reloadId, $userId));
        } catch (\Throwable $e) {
            $this->logger->error('Reload credited, and a listener of that failed', ['user_id' => $userId, 'reload_id' => $reloadId, 'error' => $e->getMessage()]);
        }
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
