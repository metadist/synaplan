<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * A reload became credit. Dispatched by {@see ReloadCredit}, once per
 * reload, by the call that wrote the credit: the answer to the charge, a
 * retry, or Stripe's event, whichever came first.
 *
 * {@see ReloadReceipt} listens and sends the receipt. A listener that
 * throws is logged and ignored: the credit stays written.
 */
final readonly class ReloadCredited
{
    public function __construct(
        public int $reloadId,
        public int $userId,
    ) {
    }
}
