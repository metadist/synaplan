<?php

declare(strict_types=1);

namespace App\Service\Iam\Erasure;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Repository\PartnerRepository;
use App\Service\Iam\Partner\PartnerCustomers;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The account's place in the partner registry. Its link to a partner goes
 * with it, and with the link a manager's role. The partners of an erased
 * distributor stay, with their customers, and move under the operator.
 */
#[AsTaggedItem(priority: 73)]
final readonly class PartnerEraser implements UserDataEraserInterface
{
    public function __construct(
        private PartnerCustomers $customers,
        private PartnerRepository $partners,
    ) {
    }

    public function erase(UserErasure $erasure): void
    {
        $this->customers->forget($erasure->userId);
        $this->partners->releaseDistributor($erasure->userId);
    }

    public static function covers(): array
    {
        return [PartnerCustomer::class, Partner::class];
    }
}
