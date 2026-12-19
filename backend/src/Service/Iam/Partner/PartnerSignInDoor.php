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
 * A registry that cannot be read or written is logged, and the person signs
 * in, with one exception: a manager role that the token no longer carries
 * and that could not be ended. A session does not start or go on with a
 * role the partner took away, so that sign-in and that refresh are refused
 * until the role's end can be written.
 *
 * The registry writes its rows at once and never through the unit of work,
 * so a write that fails leaves the entity manager of the sign-in as it was.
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

    /**
     * Whether the partner takes a person who has no account yet, as the
     * partner's row says it now. Asked in the transaction that stores the
     * account, the row stays held until that ends: a pause that commits
     * first refuses the account, and a later one finds it there.
     */
    public function admitsNewAccount(OidcProvider $signIn): bool
    {
        try {
            return $this->customers->takesNewCustomers($this->registry->forSignIn($signIn));
        } catch (\Throwable $e) {
            $this->logger->error('Partner registry could not be read at a first sign-in', ['provider' => $signIn->key, 'exception' => $e]);

            return true;
        }
    }

    /**
     * @param array<string, mixed> $claims claims of a token the partner's issuer signed
     *
     * @return bool false when the token does not carry the manager role and the role an earlier token gave could not be ended
     */
    public function entered(OidcProvider $signIn, User $user, array $claims): bool
    {
        try {
            $partner = $this->registry->forSignIn($signIn);
            $this->customers->link($user, $partner, PartnerCustomer::VIA_OIDC, (int) $user->getId());
            $this->applyRole($signIn, $partner, (int) $user->getId(), $claims);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Partner registry could not be written at a sign-in', [
                'provider' => $signIn->key,
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }

        return !$this->keepsARoleTheTokenLacks($signIn, (int) $user->getId(), $claims);
    }

    /**
     * @param array<string, mixed> $claims claims of the access token a refresh returned
     *
     * @return bool false when the token does not carry the manager role and the role an earlier token gave could not be ended
     */
    public function refreshed(OidcProvider $signIn, User $user, array $claims): bool
    {
        if (null === $signIn->slug) {
            return true;
        }
        try {
            // Also when the sign-in names no role any more: a role it gave
            // earlier ends with this token, not with the next sign-in.
            $partner = $this->registry->bySlug($signIn->slug);
            if ($partner instanceof Partner) {
                $this->applyRole($signIn, $partner, (int) $user->getId(), $claims);
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Partner manager role could not be checked at a refresh', [
                'provider' => $signIn->key,
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }

        return !$this->keepsARoleTheTokenLacks($signIn, (int) $user->getId(), $claims);
    }

    /**
     * After a failure: whether the account stays a manager by a claim that
     * this token does not carry. The role's end is tried once more on its
     * own, so only a role that really cannot be ended refuses a session,
     * and not another part of the registry that failed before it.
     *
     * @param array<string, mixed> $claims
     */
    private function keepsARoleTheTokenLacks(OidcProvider $signIn, int $userId, array $claims): bool
    {
        if ($this->holds($signIn, $claims)) {
            return false;
        }
        try {
            $link = $this->customers->of($userId);
        } catch (\Throwable) {
            // Where the registry cannot be read, no role is answered from it either.
            return false;
        }
        if (null === $link || PartnerCustomer::ROLE_MANAGER !== $link['role'] || PartnerCustomer::ROLE_VIA_CLAIM !== $link['roleVia']) {
            return false;
        }
        try {
            if ($this->customers->endClaimRole($userId)) {
                $this->logger->error('Partner manager role ended without its audit row', ['provider' => $signIn->key, 'user_id' => $userId]);
            }

            return false;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function holds(OidcProvider $signIn, array $claims): bool
    {
        if (!$signIn->manager->isNamed()) {
            return false;
        }
        $paths = $this->claimResolver->paths($signIn->manager->claimSpec(), $this->claimResolver->literal($signIn->client->id));

        return in_array($signIn->manager->role, $this->claimResolver->roleValues($claims, $paths), true);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function applyRole(OidcProvider $signIn, Partner $partner, int $userId, array $claims): void
    {
        $holds = $this->holds($signIn, $claims);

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
