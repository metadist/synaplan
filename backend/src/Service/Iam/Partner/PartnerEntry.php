<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

/**
 * One partner as the `PARTNERS` variable names it.
 */
final readonly class PartnerEntry
{
    /**
     * @param string|null  $distributor the email of the distributor's account; null means the operator
     * @param list<string> $managers    the emails of the accounts that may see the partner's customers
     */
    public function __construct(
        public string $slug,
        public string $name,
        public ?string $distributor,
        public string $status,
        public ?string $affiliateRef,
        public array $managers,
    ) {
    }
}
