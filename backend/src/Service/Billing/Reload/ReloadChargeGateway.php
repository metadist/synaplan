<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * The calls a reload makes to the payment provider, and nothing more.
 *
 * {@see ReloadCharger} decides what is charged and builds every parameter;
 * an implementation sends it and reads the answer. Stripe is behind
 * {@see StripeReloadChargeGateway}. The test environment answers with
 * {@see FakeReloadChargeGateway}, so no test and no end-to-end run reaches
 * Stripe.
 *
 * Every call that creates or changes something takes an idempotency key.
 * Stripe answers a repeated key with the first answer, so a request that is
 * sent twice makes one invoice and one charge.
 *
 * A call throws {@see ReloadGatewayUnavailable} when the provider cannot be
 * reached or refuses the call itself. A card that is declined is not that:
 * it is an answer, see {@see pay()}.
 */
interface ReloadChargeGateway
{
    /**
     * Creates a customer and returns its id.
     *
     * @param array<string, mixed> $params the parameters of Stripe's `Customer::create`
     */
    public function createCustomer(array $params, string $idempotencyKey): string;

    /**
     * The saved payment method a reload may charge: the default method of
     * the subscription, else the default method of the customer's invoices.
     * Null when there is none, or when it is neither a card nor Link.
     */
    public function savedMethod(string $customerId, ?string $subscriptionId): ?string;

    /**
     * What a person is shown of the method {@see savedMethod()} names: the
     * kind, and for a card its network, last four digits and expiry. Null
     * when there is no method a reload may charge.
     */
    public function savedCard(string $customerId, ?string $subscriptionId): ?ReloadCard;

    /**
     * Creates a draft invoice.
     *
     * @param array<string, mixed> $params the parameters of Stripe's `Invoice::create`
     *
     * @throws ReloadGatewayUnavailable with the kind TAX_LOCATION_MISSING when the provider cannot place the customer for tax
     */
    public function createInvoice(array $params, string $idempotencyKey): ReloadInvoice;

    /**
     * Adds one line to a draft invoice.
     *
     * @param array<string, mixed> $params the parameters of Stripe's `InvoiceItem::create`
     */
    public function addItem(array $params, string $idempotencyKey): void;

    /**
     * Finalizes a draft invoice, without letting Stripe collect it by
     * itself. From then on it has a page where the person can pay it.
     *
     * @throws ReloadGatewayUnavailable with the kind TAX_LOCATION_MISSING when the provider cannot work out the tax, because it does not know where the customer is
     */
    public function finalize(string $invoiceId, string $idempotencyKey): ReloadInvoice;

    /**
     * Charges an open invoice once.
     *
     * @param array<string, mixed> $params the parameters of Stripe's `Invoice::pay`
     */
    public function pay(string $invoiceId, array $params, string $idempotencyKey): ReloadPayment;

    /**
     * Reads an invoice as it is now.
     *
     * @throws ReloadGatewayUnavailable with the kind NO_SUCH_INVOICE when the provider does not know it
     */
    public function invoice(string $invoiceId): ReloadInvoice;

    /**
     * Takes an invoice back that nobody will pay: a draft is deleted, an
     * open one is voided. An invoice that is paid or already void is left
     * alone, and so is one the provider does not know: it is gone already.
     */
    public function discard(string $invoiceId): void;
}
