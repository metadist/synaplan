<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadCard;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Service\Billing\Reload\ReloadInvoice;
use App\Service\Billing\Reload\ReloadPayment;

/**
 * A payment provider that lets a test run code in the middle of a request:
 * directly before one call reaches the provider, or directly after its
 * answer. That is where a second request of the same person lands when two
 * tabs work on one reload. Every call itself is answered by the
 * {@see FakeReloadChargeGateway} it wraps. A test can also change what an
 * invoice reads as.
 *
 * A hook runs once, for the first call of its name, and is forgotten.
 */
final class HookedReloadGateway implements ReloadChargeGateway
{
    /** @var array<string, \Closure(): void> what runs before the named call reaches the provider */
    public array $before = [];

    /** @var array<string, \Closure(): void> what runs after the provider answered the named call */
    public array $after = [];

    /** @var (\Closure(ReloadInvoice): ReloadInvoice)|null changes what an invoice reads as, for one that was edited at the provider */
    public ?\Closure $readAs = null;

    public function __construct(
        public readonly FakeReloadChargeGateway $fake,
    ) {
    }

    public function createCustomer(array $params, string $idempotencyKey): string
    {
        return $this->around('createCustomer', fn (): string => $this->fake->createCustomer($params, $idempotencyKey));
    }

    public function savedMethod(string $customerId, ?string $subscriptionId): ?string
    {
        return $this->around('savedMethod', fn (): ?string => $this->fake->savedMethod($customerId, $subscriptionId));
    }

    public function savedCard(string $customerId, ?string $subscriptionId): ?ReloadCard
    {
        return $this->around('savedCard', fn (): ?ReloadCard => $this->fake->savedCard($customerId, $subscriptionId));
    }

    public function createInvoice(array $params, string $idempotencyKey): ReloadInvoice
    {
        return $this->around('createInvoice', fn (): ReloadInvoice => $this->fake->createInvoice($params, $idempotencyKey));
    }

    public function addItem(array $params, string $idempotencyKey): void
    {
        $this->around('addItem', function () use ($params, $idempotencyKey): void {
            $this->fake->addItem($params, $idempotencyKey);
        });
    }

    public function finalize(string $invoiceId, string $idempotencyKey): ReloadInvoice
    {
        return $this->around('finalize', fn (): ReloadInvoice => $this->fake->finalize($invoiceId, $idempotencyKey));
    }

    public function pay(string $invoiceId, array $params, string $idempotencyKey): ReloadPayment
    {
        return $this->around('pay', fn (): ReloadPayment => $this->fake->pay($invoiceId, $params, $idempotencyKey));
    }

    public function invoice(string $invoiceId): ReloadInvoice
    {
        $read = $this->around('invoice', fn (): ReloadInvoice => $this->fake->invoice($invoiceId));

        return null === $this->readAs ? $read : ($this->readAs)($read);
    }

    public function discard(string $invoiceId): void
    {
        $this->around('discard', function () use ($invoiceId): void {
            $this->fake->discard($invoiceId);
        });
    }

    /**
     * Runs one call with the hooks a test put around it.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function around(string $name, \Closure $call): mixed
    {
        $this->runOnce($this->before, $name);
        $answer = $call();
        $this->runOnce($this->after, $name);

        return $answer;
    }

    /** @param array<string, \Closure(): void> $hooks */
    private function runOnce(array &$hooks, string $name): void
    {
        $hook = $hooks[$name] ?? null;
        unset($hooks[$name]);
        if (null !== $hook) {
            $hook();
        }
    }
}
