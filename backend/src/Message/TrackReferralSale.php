<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Report to Dub that a referred account paid a subscription invoice. The
 * amount is without tax, in the smallest unit of the invoice currency.
 *
 * Queued in: async_index
 * Handled by: TrackReferralSaleHandler
 */
final readonly class TrackReferralSale
{
    public function __construct(
        public int $userId,
        public string $invoiceId,
        public int $amountCents,
        public string $currency,
    ) {
    }
}
