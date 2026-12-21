<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\User;
use App\Service\Config\Runtime\RuntimeConfigContext;
use App\Service\Config\Runtime\RuntimeConfigContributorInterface;
use App\Service\Iam\IamConfig;

/**
 * `features.iamPartners` and `partnerRole`: which partner pages the
 * signed-in account gets. The routes behind the pages ask
 * {@see PartnerRoles} again; this only decides what the navigation shows.
 */
final readonly class PartnerRuntimeConfig implements RuntimeConfigContributorInterface
{
    public function __construct(
        private IamConfig $iam,
        private PartnerRoles $roles,
    ) {
    }

    public function contribute(RuntimeConfigContext $context): array
    {
        $role = $context->user instanceof User ? $this->roles->of($context->user) : new PartnerRole();
        $manages = $role->manages;

        return [
            'features' => ['iamPartners' => $this->iam->isPartnersEnabled()],
            'partnerRole' => [
                'distributor' => $role->isDistributor(),
                'manager' => null === $manages ? null : ['slug' => $manages->getSlug(), 'name' => $manages->getName()],
            ],
        ];
    }
}
