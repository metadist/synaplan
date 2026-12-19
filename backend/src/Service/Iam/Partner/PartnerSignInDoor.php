<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Entity\User;
use App\Service\Auth\OidcClaimResolver;
use App\Service\Auth\Provider\OidcProvider;
use Psr\Log\LoggerInterface;

/**
 * What a partner's sign-in means for the partner registry.
 *
 * - An account that signs in through a partner is that partner's customer,
 *   through the door `oidc`. An account made before the registry existed is
 *   linked at its next sign-in.
 * - A paused partner makes no new account.
 * - When the sign-in names a `managerRole`, a person whose token carries
 *   that role is a manager of the partner, and a person whose token no
 *   longer carries it is not. The token is read at every sign-in and at
 *   every refresh, so a role taken away at the partner ends here with the
 *   next token. The role shows the partner's own customers and nothing
 *   else. A manager an administrator or the environment named keeps the
 *   role whatever the token says.
 *
 * Nothing here ever fails a sign-in: a registry that cannot be read or
 * written is logged, and the person signs in. The registry writes its rows
 * at once and never through the unit of work, so a write that fails leaves
 * the entity manager of the sign-in as it was.
 */
final readonly class PartnerSignInDoor
{
    public function __construct(
        private PartnerRegistry $registry,
        private PartnerCustomers $customers,
        private OidcClaimResolver $claimResolver,
        private LoggerInterface $logger,
    ) {
    }

    /** Whether the partner takes a person who has no account yet. */
    public function admitsNewAccount(OidcProvider $signIn): bool
    {
        try {
            return !$this->registry->forSignIn($signIn)->isPaused();
        } catch (\Throwable $e) {
            $this->logger->error('Partner registry could not be read at a first sign-in', ['provider' => $signIn->key, 'exception' => $e]);

            return true;
        }
    }

    /**
     * @param array<string, mixed> $claims claims of a token the partner's issuer signed
     */
    public function entered(OidcProvider $signIn, User $user, array $claims): void
    {
        try {
            $partner = $this->registry->forSignIn($signIn);
            $this->customers->link($user, $partner, PartnerCustomer::VIA_OIDC, (int) $user->getId());
            $this->applyRole($signIn, $partner, (int) $user->getId(), $claims);
        } catch (\Throwable $e) {
            $this->logger->error('Partner registry could not be written at a sign-in', [
                'provider' => $signIn->key,
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $claims claims of the access token a refresh returned
     */
    public function refreshed(OidcProvider $signIn, User $user, array $claims): void
    {
        if (null === $signIn->slug) {
            return;
        }
        try {
            // Also when the sign-in names no role any more: a role it gave
            // earlier ends with this token, not with the next sign-in.
            $partner = $this->registry->bySlug($signIn->slug);
            if ($partner instanceof Partner) {
                $this->applyRole($signIn, $partner, (int) $user->getId(), $claims);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Partner manager role could not be checked at a refresh', [
                'provider' => $signIn->key,
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function applyRole(OidcProvider $signIn, Partner $partner, int $userId, array $claims): void
    {
        $holds = false;
        if ($signIn->manager->isNamed()) {
            $paths = $this->claimResolver->paths($signIn->manager->claimSpec(), $this->claimResolver->literal($signIn->client->id));
            $holds = in_array($signIn->manager->role, $this->claimResolver->roleValues($claims, $paths), true);
        }

        try {
            $this->customers->setManager($userId, $partner, $holds, PartnerCustomer::ROLE_VIA_CLAIM, $userId);
        } catch (\Throwable $e) {
            if (!$holds && $this->customers->endClaimRole($userId, $partner)) {
                // The token no longer carries the role. Its end is written
                // even when its audit row cannot be: nobody keeps a role the
                // partner took away.
                $this->logger->error('Partner manager role ended without its audit row', [
                    'provider' => $signIn->key,
                    'user_id' => $userId,
                ]);
            }
            throw $e;
        }
    }
}
