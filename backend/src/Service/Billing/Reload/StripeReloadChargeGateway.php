<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Service\Billing\StripeApi;
use Psr\Log\LoggerInterface;
use Stripe\Customer;
use Stripe\ErrorObject;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\Invoice;
use Stripe\InvoiceItem;
use Stripe\StripeObject;
use Stripe\Subscription;

/**
 * The reload's calls to Stripe ({@see ReloadChargeGateway}).
 *
 * It sends what {@see ReloadCharger} built and adds nothing of its own to
 * an invoice. Its one decision is how to read Stripe's answer to a charge:
 * a declined card and a payment the bank wants confirmed are answers, and
 * every other error means the call did not do what it was asked to
 * ({@see ReloadGatewayUnavailable}, which also says whether Stripe answered
 * at all). Two of those errors are told apart by what Stripe reports, never
 * by what this install knows about the account: an invoice Stripe does not
 * know, and a customer Stripe cannot place for tax.
 *
 * The secret key is applied through {@see StripeApi}, which also puts the
 * install's HTTP client under the SDK.
 */
final readonly class StripeReloadChargeGateway implements ReloadChargeGateway
{
    /** The payment method types a reload may charge. */
    private const CHARGEABLE_TYPES = ['card', 'link'];

    /** Stripe's codes for a payment the person has to confirm with their bank. */
    private const NEEDS_THE_PERSON = ['authentication_required', 'invoice_payment_intent_requires_action'];

    /** The code stored for a declined charge that Stripe gave no code for. */
    private const DECLINED = 'card_declined';

    /** Stripe's code for an object it does not know. */
    private const MISSING = ErrorObject::CODE_RESOURCE_MISSING;

    /** Stripe's code for a customer whose address does not tell it which tax applies. */
    private const TAX_LOCATION = ErrorObject::CODE_CUSTOMER_TAX_LOCATION_INVALID;

    /** What Stripe writes into `automatic_tax.status` of an invoice whose customer it cannot place. */
    private const NEEDS_LOCATION = 'requires_location_inputs';

    public function __construct(
        private string $stripeSecretKey,
        private LoggerInterface $logger,
    ) {
    }

    /** Creates the customer at Stripe and returns its id. A repeated key returns the customer of the first call. */
    public function createCustomer(array $params, string $idempotencyKey): string
    {
        try {
            StripeApi::activate($this->stripeSecretKey);

            return (string) Customer::create($params, ['idempotency_key' => $idempotencyKey])->id;
        } catch (ApiErrorException $e) {
            throw $this->unavailable('customer could not be created', $e);
        }
    }

    /**
     * The default method of the subscription, or of the customer when the
     * subscription names none. A method of another type than card or Link
     * is not charged for a reload, and no other method is looked for in
     * its place.
     */
    public function savedMethod(string $customerId, ?string $subscriptionId): ?string
    {
        $method = $this->chargeableMethod($customerId, $subscriptionId);

        return null === $method ? null : (string) $method->id;
    }

    /** The kind of the saved method, and what Stripe shows of a card: network, last four digits, expiry. */
    public function savedCard(string $customerId, ?string $subscriptionId): ?ReloadCard
    {
        $method = $this->chargeableMethod($customerId, $subscriptionId);
        if (null === $method) {
            return null;
        }
        $card = $method->card ?? null;
        if (ReloadCard::KIND_CARD !== ($method->type ?? null) || !$card instanceof StripeObject) {
            return new ReloadCard(ReloadCard::KIND_LINK);
        }
        $month = $card->exp_month ?? null;
        $year = $card->exp_year ?? null;

        return new ReloadCard(
            ReloadCard::KIND_CARD,
            is_string($card->brand ?? null) ? $card->brand : null,
            is_string($card->last4 ?? null) ? $card->last4 : null,
            is_int($month) ? $month : null,
            is_int($year) ? $year : null,
        );
    }

    /**
     * The default method of the subscription, or of the customer when the
     * subscription names none, when a reload may charge it. Null for a
     * method of another type than card or Link, and when there is none.
     */
    private function chargeableMethod(string $customerId, ?string $subscriptionId): ?StripeObject
    {
        try {
            StripeApi::activate($this->stripeSecretKey);
            $method = null;
            if (null !== $subscriptionId) {
                $method = Subscription::retrieve(['id' => $subscriptionId, 'expand' => ['default_payment_method']])->default_payment_method ?? null;
            }
            if (null === $method) {
                $settings = Customer::retrieve(['id' => $customerId, 'expand' => ['invoice_settings.default_payment_method']])->invoice_settings ?? null;
                $method = $settings instanceof StripeObject ? ($settings->default_payment_method ?? null) : null;
            }
        } catch (ApiErrorException $e) {
            throw $this->unavailable('saved payment method could not be read', $e);
        }

        return $method instanceof StripeObject && in_array($method->type ?? null, self::CHARGEABLE_TYPES, true) ? $method : null;
    }

    /** Creates the draft invoice at Stripe with exactly the parameters it was given. */
    public function createInvoice(array $params, string $idempotencyKey): ReloadInvoice
    {
        try {
            StripeApi::activate($this->stripeSecretKey);

            return ReloadInvoice::fromStripe(Invoice::create($params, ['idempotency_key' => $idempotencyKey]));
        } catch (ApiErrorException $e) {
            // An object Stripe misses here is the customer, not an invoice.
            throw $this->unavailable('invoice could not be created', $e, $this->unplacedOrNull($e));
        }
    }

    /** Adds the one line of a reload to its draft invoice. */
    public function addItem(array $params, string $idempotencyKey): void
    {
        try {
            StripeApi::activate($this->stripeSecretKey);
            InvoiceItem::create($params, ['idempotency_key' => $idempotencyKey]);
        } catch (ApiErrorException $e) {
            throw $this->unavailable('invoice line could not be added', $e, $this->goneOrNull($e) ?? $this->unplacedOrNull($e));
        }
    }

    /** Finalizes the invoice and tells Stripe once more not to collect it by itself. */
    public function finalize(string $invoiceId, string $idempotencyKey): ReloadInvoice
    {
        try {
            StripeApi::activate($this->stripeSecretKey);
            // Finalizing must not hand the invoice to Stripe's own collection.
            $invoice = Invoice::constructFrom(['id' => $invoiceId])->finalizeInvoice(['auto_advance' => false], ['idempotency_key' => $idempotencyKey]);

            return ReloadInvoice::fromStripe($invoice);
        } catch (ApiErrorException $e) {
            throw $this->unavailable('invoice could not be finalized', $e, $this->goneOrNull($e) ?? $this->unplacedOrNull($e) ?? $this->unplacedByItsInvoice($invoiceId, $e));
        }
    }

    /**
     * One charge. Stripe answers a declined card with an error, and so it
     * does when the bank asks for a confirmation; both are read here and
     * returned. Any other error is passed on as not answered.
     */
    public function pay(string $invoiceId, array $params, string $idempotencyKey): ReloadPayment
    {
        try {
            StripeApi::activate($this->stripeSecretKey);
            $invoice = Invoice::constructFrom(['id' => $invoiceId])->pay($params, ['idempotency_key' => $idempotencyKey]);
        } catch (ApiErrorException $e) {
            $code = (string) $e->getStripeCode();
            $declineCode = $e instanceof CardException ? $e->getDeclineCode() : null;
            if (in_array($code, self::NEEDS_THE_PERSON, true) || in_array($declineCode, self::NEEDS_THE_PERSON, true)) {
                return ReloadPayment::needsThePerson();
            }
            if ($e instanceof CardException) {
                return ReloadPayment::declined('' !== $code ? $code : self::DECLINED);
            }

            throw $this->unavailable('invoice could not be charged', $e, $this->goneOrNull($e));
        }

        return ReloadPayment::accepted(ReloadInvoice::fromStripe($invoice));
    }

    /** Reads the invoice from Stripe as it is now: its status, and its amount without tax. */
    public function invoice(string $invoiceId): ReloadInvoice
    {
        try {
            StripeApi::activate($this->stripeSecretKey);

            return ReloadInvoice::fromStripe(Invoice::retrieve($invoiceId));
        } catch (ApiErrorException $e) {
            throw $this->unavailable('invoice could not be read', $e, $this->goneOrNull($e));
        }
    }

    /**
     * Deletes a draft, voids an invoice that is open or was written off,
     * and leaves one that is paid or already void as it is. The status is
     * read first, because Stripe refuses the wrong one of the two calls. An
     * invoice Stripe does not know is taken back already: a draft that was
     * deleted before.
     */
    public function discard(string $invoiceId): void
    {
        try {
            StripeApi::activate($this->stripeSecretKey);
            $invoice = Invoice::retrieve($invoiceId);
            $status = $invoice->status ?? null;
            if (ReloadInvoice::STATUS_DRAFT === $status) {
                $invoice->delete();
            } elseif (ReloadInvoice::STATUS_OPEN === $status || ReloadInvoice::STATUS_UNCOLLECTIBLE === $status) {
                $invoice->voidInvoice();
            }
        } catch (ApiErrorException $e) {
            if (self::MISSING === $e->getStripeCode()) {
                return;
            }

            throw $this->unavailable('invoice could not be taken back', $e);
        }
    }

    /**
     * The kind of an error of a call on an invoice: Stripe does not know
     * the invoice, or nothing this method tells apart.
     *
     * @return ReloadGatewayUnavailable::NO_SUCH_INVOICE|null
     */
    private function goneOrNull(ApiErrorException $e): ?string
    {
        return self::MISSING === $e->getStripeCode() ? ReloadGatewayUnavailable::NO_SUCH_INVOICE : null;
    }

    /**
     * The kind of an error Stripe answers when it cannot place the
     * customer for tax, read from its code.
     *
     * @return ReloadGatewayUnavailable::TAX_LOCATION_MISSING|null
     */
    private function unplacedOrNull(ApiErrorException $e): ?string
    {
        return self::TAX_LOCATION === $e->getStripeCode() ? ReloadGatewayUnavailable::TAX_LOCATION_MISSING : null;
    }

    /**
     * Whether a finalize Stripe refused under another code failed for the
     * customer's place all the same. Stripe says so on the invoice, which
     * is read once for that. When the reading fails too, the refusal keeps
     * the kind it had.
     *
     * @return ReloadGatewayUnavailable::TAX_LOCATION_MISSING|null
     */
    private function unplacedByItsInvoice(string $invoiceId, ApiErrorException $refusal): ?string
    {
        if ($refusal instanceof ApiConnectionException) {
            return null;
        }
        try {
            $tax = Invoice::retrieve($invoiceId)->automatic_tax ?? null;
        } catch (ApiErrorException) {
            return null;
        }

        return $tax instanceof StripeObject && self::NEEDS_LOCATION === ($tax->status ?? null) ? ReloadGatewayUnavailable::TAX_LOCATION_MISSING : null;
    }

    /**
     * Logs Stripe's error without any parameter of the call and returns
     * what the caller throws. A connection that failed left no answer;
     * every other error is one Stripe answered with.
     *
     * @param ReloadGatewayUnavailable::*|null $kind what the caller read from Stripe's code; null for an error without a kind of its own
     */
    private function unavailable(string $what, ApiErrorException $e, ?string $kind = null): ReloadGatewayUnavailable
    {
        $this->logger->error('Stripe reload: '.$what, ['stripe_error' => $e->getMessage(), 'stripe_code' => $e->getStripeCode()]);
        $kind ??= $e instanceof ApiConnectionException ? ReloadGatewayUnavailable::NO_ANSWER : ReloadGatewayUnavailable::REFUSED;

        return new ReloadGatewayUnavailable($what, $kind, $e);
    }
}
