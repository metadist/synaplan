<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\BillingReload;
use App\Entity\User;
use App\Model\ReloadStatus;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Repository\UserRepository;
use App\Service\Billing\StripeCustomerProfile;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Charges a reload: one a person started with a click ({@see now()}), and
 * one the account agreed to have started for it when the budget runs low
 * ({@see automatic()}).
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
 * 4. With a saved method the invoice is charged once: with the person
 *    present for a click, and without them for an automatic reload. Paid
 *    means credit, through {@see ReloadCredit}.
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
 * Only a reload that is open and holds the invoice is charged: the person
 * was told that a closed reload ended, and may have started a new one. Two
 * requests can work on one reload: a second tab, or the dialog opened
 * again. So the row is asked at every step. A reload that no longer takes
 * its invoice gets the invoice taken back ({@see invoiceFor()}). The charge
 * reads the row once more before it is sent ({@see charge()}). And a retry
 * leaves a reload alone that another request is still making
 * ({@see isBeingMade()}), and gives a reload up only as it read it, and
 * only after its invoice was taken back. A row is never locked across a
 * call to Stripe: what closes the time between the reading and the charge
 * is that order, and that Stripe pays one invoice once.
 *
 * An invoice that is paid cannot be taken back. When one is paid although
 * its reload was given up here (an answer of Stripe was lost, or the person
 * paid on the page first), {@see ReloadCredit} credits that reload as soon
 * as the payment is reported. And no call says that nothing was charged
 * while the row says paid: before such an answer the row is read once more
 * ({@see paidOrRefused()}).
 *
 * A person reaches this class through {@see \App\Controller\ReloadController}
 * only, on routes an API key cannot reach. The one call that runs without
 * a person is {@see automatic()}, and {@see AutoReload} makes it only for
 * an account that agreed to it. The amounts and the tax behaviour come
 * from the operator's settings through {@see ReloadLimits}.
 */
final readonly class ReloadCharger
{
    private const DESCRIPTION = 'Synaplan usage reload';

    /** The key of the account's Stripe customer in BPAYMENTDETAILS. */
    private const CUSTOMER_KEY = 'stripe_customer_id';

    /**
     * How long a reload without a finalized invoice counts as being made by
     * a request that still runs. A request writes the row before and after
     * its calls to Stripe, at most four in a row, and each of them ends
     * within the time-out of the HTTP client. Five minutes is longer than
     * those four can take.
     */
    private const MAKING_SECONDS = 300;

    public function __construct(
        private ReloadAdmission $admission,
        private BillingReloadRepository $reloads,
        private UserRepository $users,
        private ReloadChargeGateway $gateway,
        private ReloadCredit $credit,
        private ReloadLimits $limits,
        private ReloadSettingsChange $choices,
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
     * @throws ReloadRefused when the account may not reload, a reload is already open, Stripe needs a billing address for the tax, or Stripe did not answer
     */
    public function now(User $user, int $confirmedEur): ReloadOutcome
    {
        return $this->start($user, $this->admission->amountOfANewReload($user, $confirmedEur), ReloadTrigger::Manual);
    }

    /**
     * Starts a reload of $user that nobody clicked for, and charges the
     * saved card once, without the person. Whether the account agreed to
     * that, and whether its budget is low enough, is the caller's to check:
     * {@see AutoReload} is the only one.
     *
     * A card that is declined, or a bank that wants the payment confirmed,
     * leaves the reload open, as after a click. Nothing is tried again
     * until the person retries or ends it, so no second automatic reload
     * starts in the meantime.
     *
     * @param int $amountEur the amount the person stored for their reload
     *
     * @throws ReloadRefused when the account may not reload, a reload is already open, Stripe needs a billing address for the tax, or Stripe did not answer
     */
    public function automatic(User $user, int $amountEur): ReloadOutcome
    {
        $this->admission->assertMayReload($user);

        return $this->start($user, $amountEur, ReloadTrigger::Auto);
    }

    /**
     * Ends an open reload of $user that they do not want to pay: its
     * invoice is taken back and the account's open slot is free again.
     *
     * Only a reload that failed or waits for the person is ended. One that
     * is pending has a charge in flight or is still being made, and a
     * retry settles it. An invoice that turns out paid is credited instead:
     * the money arrived. The reload is ended as it was read here, and only
     * after its invoice was taken back, so nobody can pay for a reload that
     * is closed. Ending a reload also switches the automatic reload of the
     * account off: nothing is charged afterwards until the person says so.
     *
     * @param int|null $reloadId the reload the app asks to end; null for the open one
     *
     * @throws ReloadRefused when billing is off, the account has no such reload, the reload is pending, or Stripe did not answer
     */
    public function cancel(User $user, ?int $reloadId = null): ReloadOutcome
    {
        $this->admission->assertBillingOn();
        $open = null === $reloadId ? $this->reloads->openFor((int) $user->getId()) : $this->reloads->byId($reloadId);
        if (null === $open || $open->getUserId() !== (int) $user->getId()) {
            throw ReloadRefused::nothingOpen();
        }
        $reloadId = (int) $open->getId();
        $amount = self::wholeEuros($open);
        if (!$open->isOpen()) {
            return $this->outcome($reloadId, $amount);
        }
        if (ReloadStatus::Pending === $open->getStatus()) {
            throw ReloadRefused::inProgress();
        }

        $invoiceId = $open->getStripeInvoiceId();
        try {
            $invoice = null === $invoiceId ? null : $this->gateway->invoice($invoiceId);
            if (null !== $invoice && $invoice->isPaid()) {
                $this->creditOrEnd($user, $reloadId, $invoice);

                return $this->outcome($reloadId, $amount);
            }
            if (null !== $invoiceId) {
                $this->gateway->discard($invoiceId);
                // A paid invoice is not taken back. The person may have paid on its page between the two calls.
                $after = $this->gateway->invoice($invoiceId);
                if ($after->isPaid()) {
                    $this->creditOrEnd($user, $reloadId, $after);

                    return $this->outcome($reloadId, $amount);
                }
            }
        } catch (ReloadGatewayUnavailable $e) {
            // An invoice Stripe does not know cannot be paid: the reload ends all the same.
            if (ReloadGatewayUnavailable::NO_SUCH_INVOICE !== $e->kind) {
                $this->logger->error('Reload cancel: Stripe did not answer', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'error' => $e->getMessage()]);

                return $this->paidOrRefused($reloadId, $amount, ReloadRefused::gatewayUnavailable());
            }
        }
        if ($this->reloads->markVoidUnlessMoved($reloadId, $open->getUpdated(), $this->time())) {
            $this->logger->info('Reload ended by the person', ['user_id' => $user->getId(), 'reload_id' => $reloadId]);
            // The person took a charge back while their budget is low. With the automatic
            // reload still on, the next check would charge the same card again without
            // them, so it is switched off with its consent. They switch it on again.
            $this->choices->apply($user, null, false);
        }

        return $this->outcome($reloadId, $amount);
    }

    /**
     * Steps 1 to 3, and then the charge: takes the account's open slot,
     * makes the invoice, and charges it once.
     *
     * @throws ReloadRefused when a reload is already open, Stripe needs a billing address for the tax, or Stripe did not answer
     */
    private function start(User $user, int $amount, ReloadTrigger $trigger): ReloadOutcome
    {
        $reloadId = $this->reloads->open((int) $user->getId(), sprintf('%d.00', $amount), $trigger, $this->time());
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

            return $this->paidOrRefused($reloadId, $amount, match ($e->kind) {
                // A draft Stripe knows no more was taken back by another request, which ended the reload.
                ReloadGatewayUnavailable::NO_SUCH_INVOICE => ReloadRefused::endedMeanwhile(),
                // Stripe works out the tax and cannot place this customer: the person has to give an address first.
                ReloadGatewayUnavailable::TAX_LOCATION_MISSING => ReloadRefused::taxLocationMissing(),
                default => ReloadRefused::gatewayUnavailable(),
            });
        }
        if (null === $invoice) {
            return $this->paidOrRefused($reloadId, $amount, ReloadRefused::endedMeanwhile());
        }

        return $this->charge($user, $reloadId, $invoice, $method, $amount, ReloadTrigger::Manual === $trigger);
    }

    /**
     * Charges an open reload of $user once more, with the payment method
     * that is saved now, and answers how the reload stands.
     *
     * The app names the reload it started. When that one is closed by now,
     * the answer says how: paid, whoever booked the payment, or given up.
     * Nothing is charged then, so a person who paid is never charged again
     * by the click that asks. Without an id the open reload is meant.
     *
     * An open reload is charged the amount it was started with, and the
     * caller has to name that amount: the person saw it on the button. A
     * reload whose invoice was paid in the meantime is credited. One that
     * another request is still making is left alone and reported as
     * pending. One whose invoice nobody can pay any more, or that Stripe
     * does not know any more, is given up, as it was read here: when it
     * moved in the meantime, it stays. So every open reload has an end
     * this call can reach.
     *
     * @param int      $confirmedEur the amount the person saw on the button
     * @param int|null $reloadId     the reload the app asks about; null for the open one
     *
     * @throws ReloadRefused when the account may not reload, has no such reload, another amount is open, or Stripe did not answer
     */
    public function retry(User $user, int $confirmedEur, ?int $reloadId = null): ReloadOutcome
    {
        $this->admission->assertMayReload($user);
        $open = null === $reloadId ? $this->reloads->openFor((int) $user->getId()) : $this->reloads->byId($reloadId);
        if (null === $open || $open->getUserId() !== (int) $user->getId()) {
            throw ReloadRefused::nothingOpen();
        }
        $reloadId = (int) $open->getId();
        if (!$open->isOpen()) {
            // A paid row holds its credit, not the amount it was started with.
            return $this->outcome($reloadId, ReloadStatus::Paid === $open->getStatus() ? $confirmedEur : self::wholeEuros($open));
        }
        $amount = self::wholeEuros($open);
        if ($confirmedEur !== $amount) {
            throw ReloadRefused::amountOfTheOpenReload($amount);
        }
        if ($this->isBeingMade($open)) {
            return $this->outcome($reloadId, $amount);
        }

        try {
            $invoice = $this->invoiceToSettle($user, $open);
            $method = null === $invoice || $invoice->isPaid() ? null : $this->savedMethodOf($user, (string) $user->getStripeCustomerId());
        } catch (ReloadGatewayUnavailable $e) {
            $this->logger->error('Reload retry: Stripe did not answer', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'error' => $e->getMessage()]);

            return $this->paidOrRefused($reloadId, $amount, ReloadRefused::gatewayUnavailable());
        }

        // A retry is a click: the person is present, also for a reload that started by itself.
        return null === $invoice ? $this->outcome($reloadId, $amount) : $this->charge($user, $reloadId, $invoice, $method, $amount, true);
    }

    /**
     * The invoice of an open reload, when it is paid or can still be paid.
     * Null when nobody can pay for this reload any more. Then it was given
     * up here, as it was read: it never got an invoice, its invoice is a
     * draft or was voided, or Stripe does not know the invoice. An invoice
     * is taken back first, and only then is the reload given up.
     *
     * @throws ReloadGatewayUnavailable when Stripe did not say how the invoice stands, or did not take it back
     */
    private function invoiceToSettle(User $user, BillingReload $open): ?ReloadInvoice
    {
        $invoiceId = $open->getStripeInvoiceId();
        if (null !== $invoiceId) {
            try {
                $invoice = $this->gateway->invoice($invoiceId);
                if ($invoice->isPaid() || $invoice->isOpen()) {
                    return $invoice;
                }
                $this->gateway->discard($invoiceId);
            } catch (ReloadGatewayUnavailable $e) {
                if (ReloadGatewayUnavailable::NO_SUCH_INVOICE !== $e->kind) {
                    throw $e;
                }
                $this->logger->warning('Reload retry: Stripe does not know the invoice; the reload is given up', ['user_id' => $user->getId(), 'reload_id' => $open->getId(), 'invoice_id' => $invoiceId]);
            }
        }
        $this->reloads->markVoidUnlessMoved((int) $open->getId(), $open->getUpdated(), $this->time());

        return null;
    }

    /**
     * Whether another request is still making this reload: it is pending,
     * its invoice is not finalized yet, and its row was written within
     * {@see MAKING_SECONDS}. The row has no column that says a request is
     * alive, so its age is what tells a reload in the making from one a
     * request left behind.
     *
     * The answer can be wrong for a request that hangs longer than that.
     * Then the reload is given up here, and the request finds at its next
     * step that the row takes no invoice, takes the invoice back, and
     * charges nothing. So a wrong answer ends a reload without a charge. It
     * never leads to a charge without credit, and never to two charges.
     */
    private function isBeingMade(BillingReload $reload): bool
    {
        return ReloadStatus::Pending === $reload->getStatus()
            && null === $reload->getHostedUrl()
            && $this->time() - $reload->getUpdated() < self::MAKING_SECONDS;
    }

    /**
     * Steps 4 to 6: one charge of a finalized invoice, and what its answer
     * means for the reload. An invoice that is paid already is not charged:
     * the customer's balance at Stripe settled it when it was finalized, the
     * person paid it on its page, or an earlier charge went through and its
     * answer was lost.
     *
     * @param string|null $method  the saved card or Link method; null sends the person to the page of the invoice
     * @param bool        $present whether the person is at the screen: their bank may ask them to confirm. False for a reload that started by itself
     */
    private function charge(User $user, int $reloadId, ReloadInvoice $invoice, ?string $method, int $amount, bool $present): ReloadOutcome
    {
        if ($invoice->isPaid()) {
            $this->creditOrEnd($user, $reloadId, $invoice);

            return $this->outcome($reloadId, $amount);
        }
        if (null === $method) {
            $this->reloads->markActionRequired($reloadId, $invoice->hostedUrl, $this->time());

            return $this->outcome($reloadId, $amount);
        }

        // Only a reload that is open and holds this invoice is charged. The
        // row is read for that by one statement, directly before the charge.
        $read = $this->reloads->openHolding($reloadId, $invoice->id);
        // Every later reading of the reload refreshes the one entity Doctrine
        // holds for it. So what the attempt starts from is kept as values.
        $stood = $read?->getStatus();
        $stoodError = $read?->getErrorCode();
        $attempt = null === $read ? null : $this->attemptOf($read, $invoice->id);
        if (null === $attempt) {
            $this->logger->warning('Reload: not charged, the reload is no longer open with this invoice', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'invoice_id' => $invoice->id]);

            return $this->outcome($reloadId, $amount);
        }

        $key = $this->chargeKey($user, $attempt, $method, $present);
        $seen = $attempt->getUpdated();
        try {
            // With the person present their bank may ask them to confirm. Without them
            // it cannot, so Stripe is told that nobody is there to answer.
            $payment = $this->gateway->pay($invoice->id, ['payment_method' => $method, 'off_session' => !$present], $key);
        } catch (ReloadGatewayUnavailable $e) {
            // Without an answer it is not known whether the charge went
            // through. The reload stays pending, so a retry repeats this
            // request under the same key, and Stripe's event or that retry
            // settles it. An error Stripe answered with is kept under the
            // key: that attempt is over, and the next one needs a new key.
            $answered = ReloadGatewayUnavailable::NO_ANSWER !== $e->kind;
            if ($answered) {
                $this->endRefusedAttempt($reloadId, $stood, $stoodError);
            }
            $this->logger->error('Reload charge: Stripe did not carry it out', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'invoice_id' => $invoice->id, 'answered' => $answered, 'error' => $e->getMessage()]);

            return $this->paidOrRefused($reloadId, $amount, ReloadRefused::gatewayUnavailable());
        }

        if (ReloadPayment::PAID === $payment->kind && null !== $payment->invoice) {
            $this->creditOrEnd($user, $reloadId, $payment->invoice);
        } elseif (ReloadPayment::NEEDS_THE_PERSON === $payment->kind) {
            $this->reloads->markActionRequired($reloadId, $invoice->hostedUrl, $this->time());
        } elseif (ReloadPayment::DECLINED === $payment->kind) {
            $this->reloads->markFailed($reloadId, (string) $payment->errorCode, $this->time());
        } elseif (ReloadPayment::PROCESSING === $payment->kind) {
            // Accepted and not settled yet. Stripe's event about this payment may have
            // arrived before this answer and moved the reload: then the row keeps it.
            $this->reloads->markProcessing($reloadId, $seen, $this->time());
        }

        return $this->outcome($reloadId, $amount);
    }

    /**
     * The row a charge is sent on. A reload that failed or waited for the
     * person is made pending first ({@see BillingReloadRepository::markRetrying()}),
     * so that Stripe's report about this attempt moves it, also when the
     * report arrives before the answer to the charge. The row is read again
     * after that, so two clicks on one attempt read the same row and share
     * its key. Null when the reload was closed in the meantime.
     */
    private function attemptOf(BillingReload $read, string $invoiceId): ?BillingReload
    {
        if (ReloadStatus::Pending === $read->getStatus()) {
            return $read;
        }
        $this->reloads->markRetrying((int) $read->getId(), $this->time());

        return $this->reloads->openHolding((int) $read->getId(), $invoiceId);
    }

    /**
     * Ends an attempt that Stripe answered with an error of its own: the
     * charge never ran. A retry goes back to where the reload stood before
     * it, with its error, so the person is not shown a payment in progress.
     * BUPDATED moves forward in every case, so the next attempt is sent
     * under a new key.
     *
     * @param ReloadStatus|null $stood      the state the reload was read in before the charge
     * @param string|null       $stoodError the reason it had then
     */
    private function endRefusedAttempt(int $reloadId, ?ReloadStatus $stood, ?string $stoodError): void
    {
        match ($stood) {
            ReloadStatus::Failed => $this->reloads->markFailed($reloadId, (string) $stoodError, $this->time()),
            ReloadStatus::ActionRequired => $this->reloads->markActionRequired($reloadId, null, $this->time()),
            default => $this->reloads->noteAttempt($reloadId, $this->time()),
        };
    }

    /**
     * Paid means credit, through {@see ReloadCredit}. When the paid invoice
     * of this reload is not credited, the reload ends here: its invoice can
     * never be paid again, so it would keep the account's open slot for
     * good. {@see ReloadCredit} has logged why by then.
     */
    private function creditOrEnd(User $user, int $reloadId, ReloadInvoice $invoice): void
    {
        if ($this->credit->settle($invoice)) {
            return;
        }
        if ($this->reloads->markUncredited($reloadId, $invoice->id, ReloadCredit::NOT_CREDITED, $this->time())) {
            $this->logger->critical('Reload: ended without credit, its invoice is paid and was not credited; a person has to look at the payment', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'invoice_id' => $invoice->id]);
        }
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
     *
     * Null when the reload was ended while its invoice was made: the row
     * no longer takes the invoice. The invoice is taken back then, as a
     * draft or finalized, and nothing is charged.
     */
    private function invoiceFor(User $user, string $customerId, int $reloadId, int $amount): ?ReloadInvoice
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
            // The person pays the amount on the button: Stripe takes an empty value as "no
            // discount of the customer on this invoice".
            'discounts' => '',
            'metadata' => ['type' => ReloadInvoice::TYPE, 'user_id' => (string) $user->getId(), 'reload_id' => (string) $reloadId],
        ], $key.'-invoice');
        if (!$this->reloads->attachInvoice($reloadId, $draft->id, null, $this->time())) {
            $this->takeBack($user, $reloadId, $draft->id);

            return null;
        }

        $this->gateway->addItem([
            'customer' => $customerId,
            'invoice' => $draft->id,
            'amount' => $amount * 100,
            'currency' => ReloadInvoice::CURRENCY,
            'tax_behavior' => $this->limits->taxBehavior(),
            'description' => self::DESCRIPTION,
        ], $key.'-item');

        $invoice = $this->gateway->finalize($draft->id, $key.'-finalize');
        if (!$this->reloads->attachInvoice($reloadId, $invoice->id, $invoice->hostedUrl, $this->time())) {
            $this->takeBack($user, $reloadId, $invoice->id);

            return null;
        }

        return $invoice;
    }

    /**
     * Takes back the invoice of a reload that was ended while the invoice
     * was made, so that nobody can pay for a reload that is closed. An
     * invoice that is paid by then stays paid, and {@see ReloadCredit}
     * credits it. When Stripe does not take an invoice back, a person has
     * to: the log says so.
     */
    private function takeBack(User $user, int $reloadId, string $invoiceId): void
    {
        $context = ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'invoice_id' => $invoiceId];
        try {
            $this->gateway->discard($invoiceId);
            $this->logger->warning('Reload: ended while its invoice was made; the invoice was taken back unless it was paid by then, and no card was charged', $context);
        } catch (ReloadGatewayUnavailable $e) {
            $this->logger->critical('Reload: the invoice of a reload that was ended could not be taken back; void it at Stripe by hand', [...$context, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Ends a reload that failed before any charge: its invoice is taken
     * back and the slot is freed. When Stripe does not take the invoice
     * back either, the reload stays open, so that a retry looks at the
     * invoice again instead of leaving one behind that could still be paid.
     *
     * The call that failed may have been carried out all the same, and an
     * invoice that is paid by then stays paid: it cannot be taken back.
     * {@see ReloadCredit} credits this reload when that payment is reported.
     */
    private function giveUp(User $user, int $reloadId, ReloadGatewayUnavailable $cause): void
    {
        $this->logger->error('Reload: given up before the charge, Stripe did not carry out a call', ['user_id' => $user->getId(), 'reload_id' => $reloadId, 'kind' => $cause->kind, 'error' => $cause->getMessage()]);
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

    /**
     * The idempotency key of one attempt to charge a reload: the payment
     * method, the state of the row, and the second of its last write.
     *
     * Every answer to a charge moves that second forward
     * ({@see BillingReloadRepository::markFailed()} and its siblings), so
     * an attempt after a known answer has a new key. The key is taken from
     * the row as the charge is sent, after a retry was made pending
     * ({@see attemptOf()}). From then until the answer is stored the row
     * stands still, so two clicks on one attempt share the key and Stripe
     * charges once. The payment method is in it because
     * Stripe refuses a key that comes back with other parameters, and the
     * person may have replaced their card after an answer that was lost.
     * A charge without the person has a key of its own for the same
     * reason: a click that follows an automatic charge whose answer was
     * lost sends other parameters.
     */
    private function chargeKey(User $user, BillingReload $attempt, string $method, bool $present): string
    {
        return sprintf('%s-pay-%s-%s-%d%s', $this->keyOf($user, (int) $attempt->getId()), $method, $attempt->getStatus()->value, $attempt->getUpdated(), $present ? '' : '-off');
    }

    /** The start of every idempotency key of one reload. */
    private function keyOf(User $user, int $reloadId): string
    {
        return sprintf('reload-%d-%d', (int) $user->getId(), $reloadId);
    }

    /** The amount an open or given-up reload was started with, in whole euros. */
    private static function wholeEuros(BillingReload $reload): int
    {
        return (int) round((float) $reload->getAmount());
    }

    private function outcome(int $reloadId, int $amount): ReloadOutcome
    {
        return ReloadOutcome::of($this->reloads->byId($reloadId), $amount);
    }

    /**
     * What a call answers that is about to say nothing was charged or
     * credited. The row is read once more for it. Stripe's event may have
     * credited the reload while this call was waiting for Stripe, and then
     * the answer is that it is paid, with the credit.
     *
     * @throws ReloadRefused $refusal, unless the reload is paid
     */
    private function paidOrRefused(int $reloadId, int $amount, ReloadRefused $refusal): ReloadOutcome
    {
        $reload = $this->reloads->byId($reloadId);
        if (null === $reload || ReloadStatus::Paid !== $reload->getStatus()) {
            throw $refusal;
        }

        return ReloadOutcome::of($reload, $amount);
    }

    private function time(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
