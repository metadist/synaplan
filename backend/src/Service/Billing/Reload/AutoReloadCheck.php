<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * What one check of {@see AutoReload} did.
 *
 * `outcome` is where the reload it started stands, or null when it started
 * none. `retryInSeconds` is set when the check tried and the payment
 * provider did not carry the reload out: nothing was charged, and the
 * check is worth asking again after that many seconds, also when no usage
 * arrives in between ({@see \App\MessageHandler\CheckAutoReloadHandler}).
 */
final readonly class AutoReloadCheck
{
    public function __construct(
        public ?ReloadOutcome $outcome = null,
        public ?int $retryInSeconds = null,
    ) {
    }
}
