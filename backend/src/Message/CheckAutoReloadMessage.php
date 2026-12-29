<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Ask whether the budget of this account is low enough for the automatic
 * reload it agreed to.
 *
 * Queued by {@see \App\Service\Billing\Reload\AutoReloadTrigger} after a
 * usage row of such an account, so the charge runs in a worker and never
 * in the request that spent the money. It carries the account only: the
 * handler reads everything else as it is stored then.
 */
final readonly class CheckAutoReloadMessage
{
    public function __construct(
        public int $userId,
    ) {
    }
}
