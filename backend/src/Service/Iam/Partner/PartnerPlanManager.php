<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

/**
 * The sign-in partner that pays for an account: its slug, its name, and
 * where the person manages their account there, when the partner says so.
 * `ownPlan` says that the account still holds a plan it bought itself, in
 * Stripe or in a store: the person must stay able to manage and end it.
 */
final readonly class PartnerPlanManager
{
    public function __construct(
        public string $slug,
        public string $name,
        public ?string $accountUrl,
        public bool $ownPlan = false,
        /** The plan of its own came from an app store: the store keeps reporting it. */
        public bool $storePlan = false,
    ) {
    }
}
