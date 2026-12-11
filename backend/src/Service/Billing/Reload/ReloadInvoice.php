<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use Stripe\StripeObject;

/**
 * A Stripe invoice as the reload code reads it: which reload it belongs
 * to, whether it is paid, and how much of it is credit.
 *
 * A reload invoice is one this install created. It says so in its
 * metadata: `type = reload`, with the id of the account and the id of the
 * row in BBILLING_RELOADS. An invoice without that is not a reload,
 * whatever else it holds.
 *
 * The credit is the invoice total without tax. Tax is the state's money and
 * never becomes budget (money rule M5).
 *
 * Built by a {@see ReloadChargeGateway} from Stripe's answer and by
 * {@see ReloadInvoiceHandler} from a webhook event.
 */
final readonly class ReloadInvoice
{
    /** The value of `metadata.type` on an invoice of a reload. */
    public const TYPE = 'reload';

    /** Reloads are sold in euros. */
    public const CURRENCY = 'eur';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_OPEN = 'open';
    public const STATUS_PAID = 'paid';
    public const STATUS_VOID = 'void';
    public const STATUS_UNCOLLECTIBLE = 'uncollectible';

    /**
     * @param int         $netCents  the total excluding tax, in cents
     * @param int|null    $userId    the account in the metadata; null when the invoice is no reload or names none
     * @param int|null    $reloadId  the row of BBILLING_RELOADS in the metadata
     * @param string|null $hostedUrl where the person pays the invoice themselves; null before it is finalized
     */
    public function __construct(
        public string $id,
        public string $status,
        public string $currency,
        public int $netCents,
        public ?int $userId,
        public ?int $reloadId,
        public ?string $hostedUrl,
    ) {
    }

    /** Whether a Stripe object carries the metadata of a reload invoice. */
    public static function isReload(StripeObject $invoice): bool
    {
        $metadata = $invoice->metadata ?? null;

        return $metadata instanceof StripeObject && self::TYPE === ($metadata['type'] ?? null);
    }

    /**
     * Reads a Stripe invoice. The amount without tax is Stripe's own
     * `total_excluding_tax`. An invoice that does not carry it gets the
     * total minus the tax amounts it lists, which is the same number.
     */
    public static function fromStripe(StripeObject $invoice): self
    {
        $metadata = $invoice->metadata ?? null;
        $ours = self::isReload($invoice) && $metadata instanceof StripeObject;

        $net = $invoice->total_excluding_tax ?? null;
        if (!is_int($net)) {
            $net = (int) ($invoice->total ?? 0) - self::taxCents($invoice);
        }
        $hostedUrl = $invoice->hosted_invoice_url ?? null;

        return new self(
            (string) ($invoice->id ?? ''),
            (string) ($invoice->status ?? ''),
            strtolower((string) ($invoice->currency ?? '')),
            $net,
            $ours ? self::positiveInt($metadata['user_id'] ?? null) : null,
            $ours ? self::positiveInt($metadata['reload_id'] ?? null) : null,
            is_string($hostedUrl) && '' !== $hostedUrl ? $hostedUrl : null,
        );
    }

    public function isPaid(): bool
    {
        return self::STATUS_PAID === $this->status;
    }

    /** Finalized and not paid: the invoice can be charged, or paid on its page. */
    public function isOpen(): bool
    {
        return self::STATUS_OPEN === $this->status;
    }

    /** The tax of an invoice in cents, from whichever field its API version has. */
    private static function taxCents(StripeObject $invoice): int
    {
        $taxes = $invoice->total_taxes ?? null;
        if (!is_array($taxes)) {
            return (int) ($invoice->tax ?? 0);
        }
        $sum = 0;
        foreach ($taxes as $tax) {
            $sum += (int) ($tax['amount'] ?? 0);
        }

        return $sum;
    }

    /** A metadata value as a positive whole number, or null. Stripe stores metadata as text. */
    private static function positiveInt(mixed $value): ?int
    {
        $number = is_int($value) || is_string($value) ? filter_var($value, \FILTER_VALIDATE_INT) : false;

        return false !== $number && $number > 0 ? $number : null;
    }
}
