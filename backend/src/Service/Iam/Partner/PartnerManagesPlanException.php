<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

/**
 * A plan purchase reached an account whose sign-in partner pays for it.
 * Answered as 409 `MANAGED_BY_PARTNER` ({@see \App\EventSubscriber\PartnerPlanSaleGuard}).
 */
final class PartnerManagesPlanException extends \RuntimeException
{
    public function __construct(public readonly PartnerPlanManager $manager)
    {
        parent::__construct(sprintf('%s manages the plan of this account.', $manager->name));
    }
}
