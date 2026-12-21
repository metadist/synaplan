<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\User;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use App\Service\Iam\LevelGrantService;
use App\Service\Iam\LevelGrantSource;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The plan of an account whose sign-in partner pays for its people
 * ({@see \App\Service\Auth\Provider\OidcPartnerPlan}).
 *
 * The partner's entry is the only source: while it says `payer` `partner`,
 * the account is managed by that partner, has the partner's level as a
 * grant of the source `partner`, and is sold no plan here. A token top-up
 * stays open, since the partner's contract covers the plan and not what a
 * person uses beyond it. Nothing is stored that could outlive the entry:
 * an entry that stops paying takes the level back at the person's next
 * sign-in, and from that moment the account can buy like any other.
 */
final readonly class PartnerPaidPlan
{
    /** Where a person manages their account at the partner, in the account's details. */
    public const ACCOUNT_URL_KEY = 'partner_account_url';

    public function __construct(
        private OidcProviders $providers,
        private LevelGrantService $grants,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Bring the account in line with its partner's entry and this sign-in's
     * token: the level, and the person's own address at the partner.
     *
     * @param array<string, mixed> $claims the validated access token
     */
    public function signedIn(OidcProvider $partner, User $user, array $claims): void
    {
        $plan = $partner->plan;
        $level = $plan->partnerPays ? $plan->levelFor($claims) : null;
        $granted = $this->grants->levelFrom($user, LevelGrantSource::PARTNER);
        if (null === $level && null !== $granted) {
            $this->grants->remove($user, LevelGrantSource::PARTNER);
        } elseif (null !== $level && $level !== $granted) {
            $this->grants->replace($user, LevelGrantSource::PARTNER, $level, $partner->slug, null);
        }

        $url = $plan->partnerPays ? $plan->accountUrlFor($claims) : null;
        $details = $user->getUserDetails();
        if (($details[self::ACCOUNT_URL_KEY] ?? null) === $url) {
            return;
        }
        if (null === $url) {
            unset($details[self::ACCOUNT_URL_KEY]);
        } else {
            $details[self::ACCOUNT_URL_KEY] = $url;
        }
        $user->setUserDetails($details);
        $this->em->flush();
    }

    /**
     * The partner that pays for this account, or null when the account
     * pays for itself. Asked on every request: the entry decides, so a
     * partner that is turned off or stops paying manages nobody.
     */
    public function managerOf(User $user): ?PartnerPlanManager
    {
        $slug = $user->getOidcPartner();
        $partner = null === $slug ? null : $this->providers->get(OidcProvider::PARTNER_PREFIX.$slug);
        if (null === $partner || !$partner->enabled || !$partner->plan->partnerPays) {
            return null;
        }
        $own = $user->getUserDetails()[self::ACCOUNT_URL_KEY] ?? null;

        return new PartnerPlanManager(
            (string) $slug,
            $partner->name,
            is_string($own) && '' !== $own ? $own : ('' !== $partner->plan->accountUrl ? $partner->plan->accountUrl : null),
            PartnerOwnPlan::held($user),
        );
    }

    /**
     * A store reports a purchase for this account, already verified. The
     * subscription the account holds keeps reporting (restore, renewal,
     * recovery from a hold); any other purchase would be a new plan.
     *
     * @throws PartnerManagesPlanException
     */
    public function refuseNewStorePlan(User $user, string $purchaseId): void
    {
        $manager = $this->managerOf($user);
        if (null === $manager || PartnerOwnPlan::storePurchaseId($user) === $purchaseId) {
            return;
        }

        throw new PartnerManagesPlanException($manager);
    }
}
