<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * A person's reload as it applies now, as {@see ReloadSettings::of()} reads
 * it from `reload` in BPAYMENTDETAILS.
 */
final readonly class ReloadChoice
{
    /**
     * @param int|null    $amountEur     the credit one reload buys, in whole euros excluding tax; null when the person chose no amount and their level has no default reload
     * @param bool        $auto          whether the account may be reloaded without a click
     * @param int|null    $consentAt     Unix seconds at which the person agreed to automatic reloads; null when no consent counts now
     * @param string|null $consentSource where they agreed: `checkout` or `plan_page`
     */
    public function __construct(
        public ?int $amountEur,
        public bool $auto,
        public ?int $consentAt,
        public ?string $consentSource,
    ) {
    }
}
