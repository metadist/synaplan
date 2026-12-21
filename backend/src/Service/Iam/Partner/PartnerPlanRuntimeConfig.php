<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\User;
use App\Service\Config\Runtime\RuntimeConfigContext;
use App\Service\Config\Runtime\RuntimeConfigContributorInterface;

/**
 * `managedBy`: the sign-in partner that pays for the signed-in account, or
 * null. The app then offers no plan and links to the partner instead. The
 * routes that sell a plan ask {@see PartnerPaidPlan} again.
 */
final readonly class PartnerPlanRuntimeConfig implements RuntimeConfigContributorInterface
{
    public function __construct(
        private PartnerPaidPlan $plans,
    ) {
    }

    public function contribute(RuntimeConfigContext $context): array
    {
        $manager = $context->user instanceof User ? $this->plans->managerOf($context->user) : null;

        return [
            'managedBy' => null === $manager ? null : [
                'name' => $manager->name,
                'accountUrl' => $manager->accountUrl,
                'ownPlan' => $manager->ownPlan,
            ],
        ];
    }
}
