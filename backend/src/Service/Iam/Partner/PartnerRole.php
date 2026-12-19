<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\Partner;

/**
 * What an account is in the partner hierarchy besides a customer: the
 * distributor of some partners, the manager of its own partner, both, or
 * neither. Neither is a role of the install: an administrator stays one
 * only through `ROLE_ADMIN`.
 */
final readonly class PartnerRole
{
    /**
     * @param list<Partner> $distributes the partners added under this account
     * @param Partner|null  $manages     the partner whose customers this account may see
     */
    public function __construct(
        public array $distributes = [],
        public ?Partner $manages = null,
    ) {
    }

    public function isDistributor(): bool
    {
        return [] !== $this->distributes;
    }
}
