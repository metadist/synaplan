<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\User;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Iam\Partner\PartnerSignInDoor;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * The account a validated OIDC session token belongs to.
 *
 * A partner's token opens only the account its own issuer and subject are
 * linked to (`BEXTERNALIDENTITIES`, source `oidc:<issuer>`), and only if
 * that account is the partner's. Nothing else is tried: no `oidc_sub`, no
 * email, no user name, so a subject or an address that another issuer's
 * account shares never opens that account.
 *
 * The main provider keeps its lookup for its own accounts: `oidc_sub`, then
 * the email, then the user name. Each step skips an account a partner
 * manages, so the main provider never reaches one.
 */
final readonly class OidcSessionAccounts
{
    public function __construct(
        private UserRepository $users,
        private Connection $connection,
        private ExternalIdentityRepository $identities,
        private LoggerInterface $logger,
        private ?PartnerSignInDoor $partnerDoor = null,
    ) {
    }

    /**
     * The account of the access token a refresh has just returned. A
     * partner's token also says whether the person still holds the
     * partner's manager role.
     *
     * @param array<string, mixed> $claims claims of a token that `$provider` validated
     */
    public function refreshed(OidcProvider $provider, array $claims): ?User
    {
        $user = $this->find($provider, $claims);
        if ($user instanceof User && !$provider->isMain()) {
            $this->partnerDoor?->refreshed($provider, $user, $claims);
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $claims claims of a token that `$provider` validated
     */
    public function find(OidcProvider $provider, array $claims): ?User
    {
        return $provider->isMain() ? $this->mainAccount($claims) : $this->partnerAccount($provider, $claims);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function partnerAccount(OidcProvider $partner, array $claims): ?User
    {
        $sub = $claims['sub'] ?? null;
        if (!is_string($sub) || '' === $sub || null === $partner->client->issuer) {
            return null;
        }

        $source = 'oidc:'.$partner->client->issuer;
        $identity = $this->identities->findOneByTriple($source, '', $sub);
        // The identity key ignores case: a row that differs from the token
        // in any byte belongs to another subject.
        if (null === $identity || $source !== $identity->getSource() || $sub !== $identity->getExternalId()) {
            return null;
        }
        $user = $this->users->find($identity->getUserId());

        return $user instanceof User && $partner->slug === $user->getOidcPartner() ? $user : null;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function mainAccount(array $claims): ?User
    {
        $sub = $claims['sub'] ?? null;
        if ($sub) {
            $sql = "SELECT BID FROM BUSER WHERE JSON_UNQUOTE(JSON_EXTRACT(BUSERDETAILS, '$.oidc_sub')) = :sub LIMIT 1";

            try {
                $stmt = $this->connection->prepare($sql);
                $stmt->bindValue('sub', $sub);
                $row = $stmt->executeQuery()->fetchAssociative();

                if ($row && isset($row['BID'])) {
                    return $this->mainOnly($this->users->find($row['BID']));
                }
            } catch (\Exception $e) {
                $this->logger->debug('OIDC sub lookup failed, falling back to email', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Keycloak access tokens may lack 'sub' but carry 'email'.
        if (isset($claims['email'])) {
            return $this->mainOnly($this->users->findOneBy(['mail' => $claims['email']]));
        }

        if (isset($claims['preferred_username'])) {
            return $this->mainOnly($this->users->findOneBy(['mail' => $claims['preferred_username']]));
        }

        $this->logger->warning('OIDC token has no sub, email, or username to identify user', [
            'provider' => OidcProvider::MAIN_KEY,
        ]);

        return null;
    }

    private function mainOnly(?User $user): ?User
    {
        return null !== $user && null === $user->getOidcPartner() ? $user : null;
    }
}
