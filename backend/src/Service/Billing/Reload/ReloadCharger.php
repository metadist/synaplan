<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Repository\UserRepository;
use App\Service\Billing\StripeCustomerProfile;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Charges a reload that a person started with a click.
 *
 * A reload is one Stripe invoice over one line. The steps, in this order:
 *
 * 1. A pending row takes the account's open slot in BBILLING_RELOADS. An
 *    account has one reload in flight, so a second click is refused here.
 * 2. The payment method is looked up: the default method of the running
 *    subscription, else that of the customer, and only a card or Link. An
 *    account that never paid gets its Stripe customer first.
 * 3. The invoice is created, gets its one line, and is finalized. Stripe
 *    never collects it by itself (`auto_advance = false`): every charge is
 *    one call from here.
 * 4. With a saved method the invoice is charged once, with the person
 *    present. Paid means credit, through {@see ReloadCredit}.
 * 5. Without a saved method, or when the bank wants the payment confirmed,
 *    the reload waits for the person, who pays on the page of the invoice.
 * 6. A declined card leaves the reload failed and the invoice open. Nothing
 *    is tried again until the person asks for it ({@see retry()}).
 *
 * Every call to Stripe that creates or changes something carries an
 * idempotency key that starts with `reload-{account}-{reload}`, followed by
 * the step. So a request that reaches Stripe twice makes one invoice, one
 * line and one charge.
 *
 * Nothing in this class runs without a person: it is called by
 * {@see \App\Controller\ReloadController} only, on routes an API key cannot
 * reach. The amounts and the tax behaviour come from the operator's
 * settings through {@see ReloadLimits}.
 */
final readonly class ReloadCharger
{
    private const DESCRIPTION = 'Synaplan usage reload';

    /** The key of the account's Stripe customer in BPAYMENTDETAILS. */
    private const CUSTOMER_KEY = 'stripe_customer_id';

    public function __construct(
        private ReloadAdmission $admission,
        private BillingReloadRepository $reloads,
        private UserRepository $users,
        private ReloadChargeGateway $gateway,
        private ReloadCredit $credit,
        private ReloadLimits $limits,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private bool $stripeAutomaticTaxEnabled,
    ) {
    }

    /**
     * Starts a reload of $user and charges it once.
     *
     * @param int $confirmedEur the amount the person saw on the button
     *
     * @throws ReloadRefused when the account may not reload, a reload is already open, or Stripe did not answer
     */
    public function now(User $user, int $confirmedEur): ReloadOutcome
    {
        $amount = $this->admission->amountOfANewReload($user, $confirmedEur);
        $reloadId = $this->reloads->open((int) $user->getId(), sprintf('%d.00', $amount), ReloadTrigger::Manual, $this->time());
        if (null === $reloadId) {
            throw ReloadRefused::alreadyOpen();
        }

        try {
            $customerId = $this->customerOf($user, $reloadId);
            $method = $this->savedMethodOf($user, $customerId);
            $invoice = $this->invoiceFor($user, $customerId, $reloadId, $amount);
        } catch (ReloadGatewayUnavailable $e) {
            // No charge was asked for yet, so the reload can be given up.
            $this->giveUp($user, $reloadId, $e);

            throw ReloadRefused::gatewayUnavailable();
        }

        return $this->charge($user, $reloadId, $invoice, $method, $amount);
    }

    /**
     * Charges the open reload of $user once more, with the payment method
     * that is saved now. A reload whose invoice was paid in the meantime is
     * credited. One whose invoice nobody can pay any more is given up.
     *
     * @throws ReloadRefused when the account may not reload, has no open reload, or Stripe did not answer
     */
    public function retry(User $user): ReloadOutcome
    {
        $this->admission->assertMayReload($user);
        $open = $this->reloads->openFor((int) $user->getId());
        if (null === $open) {
            throw ReloadRefused::nothingOpen();
        }
        $reloadId = (int) $open->getId();
        $amount = (int) round((float) $open->getAmount());
        $invoiceId = $open->getStripeInvoiceId();
        if (null === $invoiceId) {
            // The reload never got as far as an invoice: there is nothing to pay.
            $this->reloads->markVoid($reloadId, $this->time());

            return $this->outcome($reloadId, $amount);
        }

        try {
            $invoice = $this->gateway->invoice($invoiceId);
            if ($invoice->isPaid()) {
                $this->credit->settle($invoice);

                return $this->outcome($reloadId, $amount);
            }
            if (!$invoice->isOpen()) {
                // A draft, or an invoice that was voided: nobody can pay it.
                $this->gateway->discard($invoiceId);
                $this->reloads->markVoid($reloadId, $this->time());

                return $this->outcome($reloadId, $amount);
            }
            $method = $this->savedMethodOf($user, (string) $user->getStripeCustomerId());
        } catch (ReloadGatewayUnavailable $e) {
            $this->logger->error('Reload retry: Stripe did not answer', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'error' => $e->getMessage()]);

            throw ReloadRefused::gatewayUnavailable();
        }

        return $this->charge($user, $reloadId, $invoice, $method, $amount);
    }

    /**
     * Steps 4 to 6: one charge of a finalized invoice, and what its answer
     * means for the reload.
     *
     * @param string|null $method the saved card or Link method; null sends the person to the page of the invoice
     */
    private function charge(User $user, int $reloadId, ReloadInvoice $invoice, ?string $method, int $amount): ReloadOutcome
    {
        if (null === $method) {
            $this->reloads->markActionRequired($reloadId, $invoice->hostedUrl, $this->time());

            return $this->outcome($reloadId, $amount);
        }

        // A new attempt gets a new key; two clicks on the same attempt share one.
        $attempt = $this->reloads->byId($reloadId);
        $key = sprintf('%s-pay-%s-%d', $this->keyOf($user, $reloadId), $attempt?->getStatus()->value, (int) $attempt?->getUpdated());
        try {
            // The person is present: their bank may ask them to confirm.
            $payment = $this->gateway->pay($invoice->id, ['payment_method' => $method, 'off_session' => false], $key);
        } catch (ReloadGatewayUnavailable $e) {
            // Whether the charge went through is not known. The reload stays
            // open with its invoice; Stripe's event or a retry settles it.
            $this->logger->error('Reload charge: Stripe did not answer', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'invoice_id' => $invoice->id, 'error' => $e->getMessage()]);

            throw ReloadRefused::gatewayUnavailable();
        }

        if (ReloadPayment::PAID === $payment->kind && null !== $payment->invoice) {
            $this->credit->settle($payment->invoice);
        } elseif (ReloadPayment::NEEDS_THE_PERSON === $payment->kind) {
            $this->reloads->markActionRequired($reloadId, $invoice->hostedUrl, $this->time());
        } elseif (ReloadPayment::DECLINED === $payment->kind) {
            $this->reloads->markFailed($reloadId, (string) $payment->errorCode, $this->time());
        }

        return $this->outcome($reloadId, $amount);
    }

    /**
     * The Stripe customer of $user. An account that never paid has none:
     * it is created with what the checkout sends for a new customer, and
     * its id is stored as one key, so nothing else in the payment details
     * is touched.
     */
    private function customerOf(User $user, int $reloadId): string
    {
        $customerId = $user->getStripeCustomerId();
        if (is_string($customerId) && '' !== $customerId) {
            return $customerId;
        }

        $customerId = $this->gateway->createCustomer(StripeCustomerProfile::of($user), $this->keyOf($user, $reloadId).'-customer');
        $this->users->storePaymentDetail($user, self::CUSTOMER_KEY, $customerId);
        $this->logger->info('Stripe customer created for a reload', ['user_id' => $user->getId(), 'stripe_customer_id' => $customerId]);

        return $customerId;
    }

    /**
     * The saved method that may be charged for $user, or null. Only an
     * account whose Stripe subscription runs has one to charge. Any other
     * account pays on the page of the invoice, also when Stripe still holds
     * a card of an earlier or unpaid subscription.
     */
    private function savedMethodOf(User $user, string $customerId): ?string
    {
        if (ReloadPayer::Stripe !== ReloadPayer::of($user)) {
            return null;
        }

        return $this->gateway->savedMethod($customerId, ReloadPayer::stripeSubscriptionId($user));
    }

    /**
     * Step 3: the finalized invoice of a reload. The row learns the invoice
     * as soon as Stripe has made it, so a failure after that can still take
     * the invoice back.
     */
    private function invoiceFor(User $user, string $customerId, int $reloadId, int $amount): ReloadInvoice
    {
        $key = $this->keyOf($user, $reloadId);
        $draft = $this->gateway->createInvoice([
            'customer' => $customerId,
            'collection_method' => 'charge_automatically',
            // Stripe must never collect or retry this invoice by itself.
            'auto_advance' => false,
            'automatic_tax' => ['enabled' => $this->stripeAutomaticTaxEnabled],
            'currency' => ReloadInvoice::CURRENCY,
            // Only the line below belongs on it, whatever else waits for the customer's next invoice.
            'pending_invoice_items_behavior' => 'exclude',
            'metadata' => ['type' => ReloadInvoice::TYPE, 'user_id' => (string) $user->getId(), 'reload_id' => (string) $reloadId],
        ], $key.'-invoice');
        $this->reloads->attachInvoice($reloadId, $draft->id, null, $this->time());

        $this->gateway->addItem([
            'customer' => $customerId,
            'invoice' => $draft->id,
            'amount' => $amount * 100,
            'currency' => ReloadInvoice::CURRENCY,
            'tax_behavior' => $this->limits->taxBehavior(),
            'description' => self::DESCRIPTION,
        ], $key.'-item');

        $invoice = $this->gateway->finalize($draft->id, $key.'-finalize');
        $this->reloads->attachInvoice($reloadId, $invoice->id, $invoice->hostedUrl, $this->time());

        return $invoice;
    }

    /**
     * Ends a reload that failed before any charge: its invoice is taken
     * back and the slot is freed. When Stripe does not take the invoice
     * back either, the reload stays open, so that a retry looks at the
     * invoice again instead of leaving one behind that could still be paid.
     */
    private function giveUp(User $user, int $reloadId, ReloadGatewayUnavailable $cause): void
    {
        $this->logger->error('Reload: Stripe did not answer before the charge', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'error' => $cause->getMessage()]);
        $invoiceId = $this->reloads->byId($reloadId)?->getStripeInvoiceId();
        if (null !== $invoiceId) {
            try {
                $this->gateway->discard($invoiceId);
            } catch (ReloadGatewayUnavailable $e) {
                $this->logger->error('Reload: the invoice could not be taken back; the reload stays open', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'invoice_id' => $invoiceId, 'error' => $e->getMessage()]);

                return;
            }
        }
        $this->reloads->markVoid($reloadId, $this->time());
    }

    /** The start of every idempotency key of one reload. */
    private function keyOf(User $user, int $reloadId): string
    {
        return sprintf('reload-%d-%d', (int) $user->getId(), $reloadId);
    }

    private function outcome(int $reloadId, int $amount): ReloadOutcome
    {
        return ReloadOutcome::of($this->reloads->byId($reloadId), $amount);
    }

    private function time(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
