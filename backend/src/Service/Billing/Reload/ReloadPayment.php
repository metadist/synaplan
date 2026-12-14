<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * The answer to one charge of a reload invoice
 * ({@see ReloadChargeGateway::pay()}).
 *
 * Four things can happen. The invoice is paid. The charge was accepted and
 * is not settled yet. The bank wants the person to confirm the payment,
 * which they do on the page of the invoice. Or the card was declined, with
 * the provider's code for why.
 */
final readonly class ReloadPayment
{
    public const PAID = 'paid';
    public const PROCESSING = 'processing';
    public const NEEDS_THE_PERSON = 'needs_the_person';
    public const DECLINED = 'declined';

    /**
     * @param ReloadInvoice|null $invoice   the invoice after the charge, when the provider returned it
     * @param string|null        $errorCode why a declined charge was declined
     */
    private function __construct(
        public string $kind,
        public ?ReloadInvoice $invoice = null,
        public ?string $errorCode = null,
    ) {
    }

    /** The provider accepted the charge: the invoice is paid, or still open while the payment settles. */
    public static function accepted(ReloadInvoice $invoice): self
    {
        return new self($invoice->isPaid() ? self::PAID : self::PROCESSING, $invoice);
    }

    public static function needsThePerson(): self
    {
        return new self(self::NEEDS_THE_PERSON);
    }

    public static function declined(string $errorCode): self
    {
        return new self(self::DECLINED, null, $errorCode);
    }
}
