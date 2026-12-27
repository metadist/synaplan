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
 * ({@see payOnItsPage()}), write an invoice off ({@see writeOff()}), add
 * tax, or make a call fail.
 *
 * An invoice id holds the reload, the account and the customer
 * (`in_fake_{reload}_{account}_{customer}`), so an instance that did not
 * create the invoice can still answer for it as an open one. Such an
 * invoice has no amount here, so it is never reported as paid: a card that
 * would pay it is refused instead ({@see pay()}).
 *
 * It refuses what Stripe refuses, with the error a failed call arrives as:
 * a line or a finalize for an invoice that is no draft, a charge of one that
 * is not open, and every call for a draft that was taken back, which Stripe
 * deletes. A charge that repeats an idempotency key gets the answer of the
 * first one and charges nothing.
 */
final class FakeReloadChargeGateway implements ReloadChargeGateway
{
    public const CARD_PAYS = 'pays';
    public const CARD_DECLINED = 'decline';
    public const CARD_NEEDS_THE_PERSON = 'confirm';
    public const NO_METHOD = 'nomethod';

    /** A card whose payment the provider accepts and settles later: the invoice stays open. Set with {@see useCard()} only. */
    public const CARD_PROCESSING = 'processing';

    public const METHOD_ID = 'pm_fake_card';

    /** What a draft becomes when it is taken back: Stripe deletes it and knows it no more. */
    private const DELETED = 'deleted';

    /** The statuses in which the page of an invoice still takes a payment. */
    private const PAYABLE_ON_ITS_PAGE = [ReloadInvoice::STATUS_OPEN, ReloadInvoice::STATUS_UNCOLLECTIBLE];

    /** The tax in percent this provider puts on an invoice. */
    public int $taxPercent = 0;

    /** The name of the call that fails as if the provider did not answer, or null. */
    public ?string $unavailableAt = null;

    /** The name of the call the provider answers with an error of its own, or null. */
    public ?string $refusedAt = null;

    /** The customer's balance at the provider covers every invoice: finalizing one pays it. */
    public bool $paidAtFinalize = false;

    /** The provider works out tax and does not know where the customer is: no invoice is finalized. */
    public bool $taxLocationMissing = false;

    /**
     * Every call in the order it was made.
     *
     * @var list<array{call: string, params: array<string, mixed>, key: string|null}>
     */
    public array $calls = [];

    /** @var array<string, array{status: string, customer: string, net: int, user: int, reload: int, finalized: bool, rebuilt: bool}> */
    private array $invoices = [];

    /** @var array<string, ReloadPayment> the answer to every charge, by its idempotency key */
    private array $charges = [];

    /** @var array<string, string> how the card of a customer behaves, where a test said so */
    private array $cards = [];

    /** @var array<string, string> the saved method of a customer, where a test replaced it */
    private array $methods = [];

    public function createCustomer(array $params, string $idempotencyKey): string
    {
        $this->called('createCustomer', $params, $idempotencyKey);

        return 'cus_fake_'.substr(hash('sha256', $idempotencyKey), 0, 16);
    }

    public function savedMethod(string $customerId, ?string $subscriptionId): ?string
    {
        $this->called('savedMethod', ['customer' => $customerId, 'subscription' => $subscriptionId], null);

        return self::NO_METHOD === $this->cardOf($customerId) ? null : ($this->methods[$customerId] ?? self::METHOD_ID);
    }

    /** A card every customer has unless its id says `nomethod`: a Visa that ends in 4242. */
    public function savedCard(string $customerId, ?string $subscriptionId): ?ReloadCard
    {
        $this->called('savedCard', ['customer' => $customerId, 'subscription' => $subscriptionId], null);

        return self::NO_METHOD === $this->cardOf($customerId) ? null : new ReloadCard(ReloadCard::KIND_CARD, 'visa', '4242', 12, 2031);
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
            'rebuilt' => false,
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
        $this->mustBe($id, ReloadInvoice::STATUS_DRAFT, 'a line is added to a draft only');
        $this->invoices[$id]['net'] += $inclusive ? (int) round($amount * 100 / (100 + $this->taxPercent)) : $amount;
    }

    /**
     * Opens a draft: from now on it has a page and can be paid. With
     * {@see $paidAtFinalize} there is nothing left to pay, and it is paid
     * at once. With {@see $taxLocationMissing} it stays a draft.
     */
    public function finalize(string $invoiceId, string $idempotencyKey): ReloadInvoice
    {
        $this->called('finalize', ['invoice' => $invoiceId], $idempotencyKey);
        $this->mustBe($invoiceId, ReloadInvoice::STATUS_DRAFT, 'only a draft is finalized');
        if ($this->taxLocationMissing) {
            throw new ReloadGatewayUnavailable('The fake provider cannot work out the tax: it does not know where the customer is.', ReloadGatewayUnavailable::TAX_LOCATION_MISSING);
        }
        $this->invoices[$invoiceId]['status'] = $this->paidAtFinalize ? ReloadInvoice::STATUS_PAID : ReloadInvoice::STATUS_OPEN;
        $this->invoices[$invoiceId]['finalized'] = true;

        return $this->read($invoiceId);
    }

    /**
     * Charges the card of the invoice's customer: it pays, is declined, its
     * bank asks the person, or the payment is accepted and settles later.
     * Only an open invoice is charged, and a key that was sent before gets
     * the answer it got then.
     */
    public function pay(string $invoiceId, array $params, string $idempotencyKey): ReloadPayment
    {
        $this->called('pay', ['invoice' => $invoiceId] + $params, $idempotencyKey);
        if (isset($this->charges[$idempotencyKey])) {
            return $this->charges[$idempotencyKey];
        }
        $this->mustBe($invoiceId, ReloadInvoice::STATUS_OPEN, 'only an open invoice is charged');

        return $this->charges[$idempotencyKey] = $this->chargeCardOf($invoiceId);
    }

    public function invoice(string $invoiceId): ReloadInvoice
    {
        $this->called('invoice', ['invoice' => $invoiceId], null);
        $this->known($invoiceId);

        return $this->read($invoiceId);
    }

    /**
     * Deletes a draft, voids an invoice that is open or was written off,
     * and leaves a paid, a void or an unknown one as it is.
     */
    public function discard(string $invoiceId): void
    {
        $this->called('discard', ['invoice' => $invoiceId], null);
        try {
            $this->known($invoiceId);
        } catch (ReloadGatewayUnavailable) {
            return;
        }
        $status = $this->invoices[$invoiceId]['status'];
        if (ReloadInvoice::STATUS_DRAFT === $status) {
            $this->invoices[$invoiceId]['status'] = self::DELETED;
        } elseif (in_array($status, self::PAYABLE_ON_ITS_PAGE, true)) {
            $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_VOID;
        }
    }

    /**
     * From now on the card of $customerId behaves as $card, one of the
     * CARD_ constants or NO_METHOD. With $methodId the person saved another
     * payment method, which has an id of its own.
     */
    public function useCard(string $customerId, string $card, ?string $methodId = null): void
    {
        $this->cards[$customerId] = $card;
        if (null !== $methodId) {
            $this->methods[$customerId] = $methodId;
        }
    }

    /**
     * The person pays an invoice on its page, with whatever method they
     * enter there. The page takes a payment for an open invoice and for one
     * that was written off.
     */
    public function payOnItsPage(string $invoiceId): ReloadInvoice
    {
        $this->known($invoiceId);
        $status = $this->invoices[$invoiceId]['status'];
        if (!in_array($status, self::PAYABLE_ON_ITS_PAGE, true)) {
            throw new ReloadGatewayUnavailable(sprintf('The fake provider refuses the payment: the page of an invoice that is %s takes none.', $status), ReloadGatewayUnavailable::REFUSED);
        }
        $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_PAID;

        return $this->read($invoiceId);
    }

    /**
     * Somebody at the provider writes an open invoice off as uncollectible.
     * Nothing charges it any more, but the person can still pay it on its
     * page until it is voided.
     */
    public function writeOff(string $invoiceId): void
    {
        $this->mustBe($invoiceId, ReloadInvoice::STATUS_OPEN, 'only an open invoice is written off');
        $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_UNCOLLECTIBLE;
    }

    /** A discount of the customer at the provider takes the whole amount off an invoice. */
    public function discountAway(string $invoiceId): void
    {
        $this->known($invoiceId);
        $this->invoices[$invoiceId]['net'] = 0;
    }

    /** The provider knows the invoice no more, as after a draft was deleted there. */
    public function forget(string $invoiceId): void
    {
        $this->known($invoiceId);
        $this->invoices[$invoiceId]['status'] = self::DELETED;
    }

    /** Somebody at the provider voids an invoice. */
    public function void(string $invoiceId): void
    {
        $this->known($invoiceId);
        $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_VOID;
    }

    /** How many charges took money: the paid answers, one per idempotency key. */
    public function payments(): int
    {
        return \count(array_filter($this->charges, static fn (ReloadPayment $charge): bool => ReloadPayment::PAID === $charge->kind));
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
        if ($call === $this->refusedAt) {
            throw new ReloadGatewayUnavailable('The fake provider was told to answer '.$call.' with an error.', ReloadGatewayUnavailable::REFUSED);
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
     * One charge of an open invoice. An invoice that was rebuilt from its
     * id has no amount, so a card that pays is refused for it: a payment of
     * nothing would be worse than no answer.
     */
    private function chargeCardOf(string $invoiceId): ReloadPayment
    {
        $card = $this->cardOf($this->invoices[$invoiceId]['customer']);
        if (self::CARD_DECLINED === $card) {
            return ReloadPayment::declined('card_declined');
        }
        if (self::CARD_NEEDS_THE_PERSON === $card) {
            return ReloadPayment::needsThePerson();
        }
        if (self::CARD_PROCESSING === $card) {
            return ReloadPayment::accepted($this->read($invoiceId));
        }
        if ($this->invoices[$invoiceId]['rebuilt']) {
            throw new ReloadGatewayUnavailable('The fake provider does not know the amount of an invoice another process created.', ReloadGatewayUnavailable::REFUSED);
        }
        $this->invoices[$invoiceId]['status'] = ReloadInvoice::STATUS_PAID;

        return ReloadPayment::accepted($this->read($invoiceId));
    }

    /**
     * Makes sure an invoice is in memory. One that another process created
     * is rebuilt from its id as a finalized, unpaid invoice without an
     * amount. An id that is no fake invoice, and a draft that was taken
     * back, are refused like an invoice Stripe does not know.
     */
    private function known(string $invoiceId): void
    {
        if (self::DELETED === ($this->invoices[$invoiceId]['status'] ?? null)) {
            throw new ReloadGatewayUnavailable('No such invoice at the fake provider: the draft was deleted.', ReloadGatewayUnavailable::NO_SUCH_INVOICE);
        }
        if (isset($this->invoices[$invoiceId])) {
            return;
        }
        if (1 !== preg_match('/^in_fake_(\d+)_(\d+)_(.*)$/', $invoiceId, $parts)) {
            throw new ReloadGatewayUnavailable('No such invoice at the fake provider.', ReloadGatewayUnavailable::NO_SUCH_INVOICE);
        }
        $this->invoices[$invoiceId] = [
            'status' => ReloadInvoice::STATUS_OPEN,
            'customer' => $parts[3],
            'net' => 0,
            'user' => (int) $parts[2],
            'reload' => (int) $parts[1],
            'finalized' => true,
            'rebuilt' => true,
        ];
    }

    /** Refuses a call for an invoice that is not in the one status the call needs. */
    private function mustBe(string $invoiceId, string $status, string $rule): void
    {
        $this->known($invoiceId);
        $now = $this->invoices[$invoiceId]['status'];
        if ($status !== $now) {
            throw new ReloadGatewayUnavailable(sprintf('The fake provider refuses the call: %s, and this invoice is %s.', $rule, $now), ReloadGatewayUnavailable::REFUSED);
        }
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
