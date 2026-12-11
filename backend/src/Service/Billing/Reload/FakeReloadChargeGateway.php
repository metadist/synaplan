<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * The payment provider of the test environment: it answers a reload's
 * calls from memory and never opens a connection.
 *
 * Registered only under `when@test` in `config/services.yaml`, where it
 * replaces {@see StripeReloadChargeGateway}. PHPUnit and the end-to-end
 * stack both run in that environment, so no test charges anything.
 *
 * How a customer's card behaves is written into the customer id, because
 * the end-to-end stack starts a new process for every request and has
 * nothing else to remember it by: an id that contains `decline` has a card
 * that is declined, `confirm` one whose bank asks the person, `nomethod`
 * no saved method. Every other customer has a card that pays. A PHPUnit
 * test that keeps one instance for several requests can change that for a
 * customer ({@see useCard()}), let an invoice be paid on its page
 * ({@see payOnItsPage()}), add tax, or make a call fail.
 *
 * An invoice id holds the reload, the account and the customer
 * (`in_fake_{reload}_{account}_{customer}`), so an instance that did not
 * create the invoice can still answer for it as an open one.
 */
final class FakeReloadChargeGateway implements ReloadChargeGateway
{
    public const CARD_PAYS = 'pays';
    public const CARD_DECLINED = 'decline';
    public const CARD_NEEDS_THE_PERSON = 'confirm';
    public const NO_METHOD = 'nomethod';

    public const METHOD_ID = 'pm_fake_card';

    /** The tax in percent this provider puts on an invoice. */
    public int $taxPercent = 0;

    /** The name of the call that fails as if the provider did not answer, or null. */
    public ?string $unavailableAt = null;

    /**
     * Every call in the order it was made.
     *
     * @var list<array{call: string, params: array<string, mixed>, key: string|null}>
     */
    public array $calls = [];

    /** @var array<string, array{status: string, customer: string, net: int, user: int, reload: int, finalized: bool}> */
    private array $invoices = [];

    /** @var array<string, string> how the card of a customer behaves, where a test said so */
    private array $cards = [];

    public function createCustomer(array $params, string $idempotencyKey): string
    {
        $this->called('createCustomer', $params, $idempotencyKey);

        return 'cus_fake_'.substr(hash('sha256', $idempotencyKey), 0, 16);
    }

    public function savedMethod(string $customerId, ?string $subscriptionId): ?string
    {
        $this->called('savedMethod', ['customer' => $customerId, 'subscription' => $subscriptionId], null);

        return self::NO_METHOD === $this->cardOf($customerId) ? null : self::METHOD_ID;
    }

    /** Remembers a draft invoice under an id made of the reload, the account and the customer in its parameters. */
    public function createInvoice(array $params, string $idempotencyKey): ReloadInvoice
    {
        $this->called('createInvoice', $params, $idempotencyKey);
        $metadata = (array) ($params['metadata'] ?? []);
        $customer = (string) ($params['customer'] ?? '');
        $id = sprintf('in_fake_%d_%d_%s', (int) ($metadata['reload_id'] ?? 0), (int) ($metadata['user_id'] ?? 0), $customer);
        $this->invoices[$id] = [
            'status' => ReloadInvoice::STATUS_DRAFT,
            'customer' => $customer,
            'net' => 0,
            'user' => (int) ($metadata['user_id'] ?? 0),
            'reload' => (int) ($metadata['reload_id'] ?? 0),
            'finalized' => false,
        ];

        return $this->read($id);
    }

    /** Adds the line. With inclusive tax the amount holds the tax, so the net is smaller. */
    public function addItem(array $params, string $idempotencyKey): void
    {
        $this->called('addItem', $params, $idempotencyKey);
        $id = (string) ($params['invoice'] ?? '');
        $amount = (int) ($params['amount'] ?? 0);
        $inclusive = ReloadLimits::TAX_INCLUSIVE === ($params['tax_behavior'] ?? null);
        $this->known($id);
        $this->invoices[$id]['net'] += $inclusive ? (int) round($amount * 100 / (100 + $this->taxPercent)) : $amount;
    }

    /** Opens the invoice: from now on it has a page and can be paid. */
    public function finalize(string $invoiceId, string $idempotencyKey): ReloadInvoice
    {
        $this->called('finalize', ['invoice' => $invoiceId], $idempotencyKey);
        $this->known($invoiceId);
        $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_OPEN;
        $this->invoices[$invoiceId]['finalized'] = true;

        return $this->read($invoiceId);
    }

    /** Charges the card of the invoice's customer: it pays, is declined, or its bank asks the person. */
    public function pay(string $invoiceId, array $params, string $idempotencyKey): ReloadPayment
    {
        $this->called('pay', ['invoice' => $invoiceId] + $params, $idempotencyKey);
        $this->known($invoiceId);
        $card = $this->cardOf($this->invoices[$invoiceId]['customer']);
        if (self::CARD_DECLINED === $card) {
            return ReloadPayment::declined('card_declined');
        }
        if (self::CARD_NEEDS_THE_PERSON === $card) {
            return ReloadPayment::needsThePerson();
        }
        $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_PAID;

        return ReloadPayment::accepted($this->read($invoiceId));
    }

    public function invoice(string $invoiceId): ReloadInvoice
    {
        $this->called('invoice', ['invoice' => $invoiceId], null);
        $this->known($invoiceId);

        return $this->read($invoiceId);
    }

    public function discard(string $invoiceId): void
    {
        $this->called('discard', ['invoice' => $invoiceId], null);
        $this->known($invoiceId);
        if (ReloadInvoice::STATUS_PAID !== $this->invoices[$invoiceId]['status']) {
            $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_VOID;
        }
    }

    /** From now on the card of $customerId behaves as $card, one of the CARD_ constants or NO_METHOD. */
    public function useCard(string $customerId, string $card): void
    {
        $this->cards[$customerId] = $card;
    }

    /** The person pays an open invoice on its page, with whatever method they enter there. */
    public function payOnItsPage(string $invoiceId): ReloadInvoice
    {
        $this->known($invoiceId);
        $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_PAID;

        return $this->read($invoiceId);
    }

    /** Somebody at the provider voids an invoice. */
    public function void(string $invoiceId): void
    {
        $this->known($invoiceId);
        $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_VOID;
    }

    /**
     * The calls of one kind, in order.
     *
     * @return list<array{call: string, params: array<string, mixed>, key: string|null}>
     */
    public function callsOf(string $call): array
    {
        return array_values(array_filter($this->calls, static fn (array $made): bool => $call === $made['call']));
    }

    /**
     * Notes a call, and fails it when a test asked for that.
     *
     * @param array<string, mixed> $params
     */
    private function called(string $call, array $params, ?string $key): void
    {
        $this->calls[] = ['call' => $call, 'params' => $params, 'key' => $key];
        if ($call === $this->unavailableAt) {
            throw new ReloadGatewayUnavailable('The fake provider was told not to answer '.$call.'.');
        }
    }

    /** How the card of a customer behaves: what a test said, else what the id says. */
    private function cardOf(string $customerId): string
    {
        if (isset($this->cards[$customerId])) {
            return $this->cards[$customerId];
        }
        foreach ([self::CARD_DECLINED, self::CARD_NEEDS_THE_PERSON, self::NO_METHOD] as $marker) {
            if (str_contains($customerId, $marker)) {
                return $marker;
            }
        }

        return self::CARD_PAYS;
    }

    /**
     * Makes sure an invoice is in memory. One that another process created
     * is rebuilt from its id as a finalized, unpaid invoice without an
     * amount; an id that is no fake invoice is refused like an unknown one.
     */
    private function known(string $invoiceId): void
    {
        if (isset($this->invoices[$invoiceId])) {
            return;
        }
        if (1 !== preg_match('/^in_fake_(\d+)_(\d+)_(.*)$/', $invoiceId, $parts)) {
            throw new ReloadGatewayUnavailable('No such invoice at the fake provider.');
        }
        $this->invoices[$invoiceId] = [
            'status' => ReloadInvoice::STATUS_OPEN,
            'customer' => $parts[3],
            'net' => 0,
            'user' => (int) $parts[2],
            'reload' => (int) $parts[1],
            'finalized' => true,
        ];
    }

    private function read(string $invoiceId): ReloadInvoice
    {
        $invoice = $this->invoices[$invoiceId];

        return new ReloadInvoice(
            $invoiceId,
            $invoice['status'],
            ReloadInvoice::CURRENCY,
            $invoice['net'],
            $invoice['user'],
            $invoice['reload'],
            $invoice['finalized'] ? 'https://invoice.example.test/'.rawurlencode($invoiceId) : null,
        );
    }
}
