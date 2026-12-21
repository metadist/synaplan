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
 * The main provider's token opens the account its subject signed in to
 * (the identity of its issuer, else a stored `oidc_sub`). Only a token
 * without a subject names its account by the address, or else the user
 * name, that the account's last sign-in stored, and then only an account
 * of the main provider. No step reaches an account a partner manages.
 */
final readonly class OidcSessionAccounts
{
    /** Token claim => the `BUSERDETAILS` key the sign-in stored it under; the first claim present decides. */
    private const array SIGN_IN_NAMES = ['email' => 'oidc_email', 'preferred_username' => 'oidc_username'];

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
     * partner's manager role. When the token no longer carries the role
     * and its end cannot be written, the session ends: nobody is answered.
     *
     * @param array<string, mixed> $claims claims of a token that `$provider` validated
     */
    public function refreshed(OidcProvider $provider, array $claims): ?User
    {
        $user = $this->find($provider, $claims);
        if ($user instanceof User && !$provider->isMain() && false === $this->partnerDoor?->refreshed($provider, $user, $claims)) {
            $this->logger->error('Partner session ended: a manager role the token no longer carries could not be ended', [
                'provider' => $provider->key,
                'user_id' => $user->getId(),
            ]);

            return null;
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
        if (is_string($sub) && '' !== $sub) {
            // The subject is the account. A subject no sign-in has linked
            // names nobody, whatever address or user name the token carries.
            return $this->mainOnly($this->bySubject($claims, $sub));
        }

        // A client without Keycloak's `basic` scope issues access tokens
        // that carry no subject. They name the account by the address, or
        // else the user name, of its last sign-in.
        foreach (self::SIGN_IN_NAMES as $claim => $stored) {
            $name = $claims[$claim] ?? null;
            if (is_string($name) && '' !== $name) {
                return $this->byLastSignIn($claims, $claim, $stored, $name);
            }
        }

        $this->logger->warning('OIDC token has no sub, email, or username to identify user', [
            'provider' => OidcProvider::MAIN_KEY,
        ]);

        return null;
    }

    /**
     * The account the subject is linked to: the identity of the token's
     * issuer, else the stored `oidc_sub` of an account from before
     * identities existed. The sign-in resolves a subject in the same order
     * ({@see \App\Service\OidcUserService}), so the session opens the
     * account the sign-in opened. Both keys ignore case, so the stored value
     * is compared again byte for byte.
     *
     * The stored subject is asked only when the issuer has no identity for
     * the subject. An identity that differs from the token in a byte is
     * another subject's: the token opens nobody, and no older row is tried
     * in its place.
     *
     * @param array<string, mixed> $claims
     */
    private function bySubject(array $claims, string $sub): ?User
    {
        $issuer = $claims['iss'] ?? null;
        $source = is_string($issuer) && '' !== $issuer ? 'oidc:'.$issuer : null;
        $identity = null === $source ? null : $this->identities->findOneByTriple($source, '', $sub);
        if (null === $identity) {
            return $this->byStoredSubject($sub);
        }
        if ($source !== $identity->getSource() || $sub !== $identity->getExternalId()) {
            $this->logger->warning('OIDC token names a subject that differs from the linked identity in case or accents', [
                'provider' => OidcProvider::MAIN_KEY,
            ]);

            return null;
        }
        $user = $this->users->find($identity->getUserId());

        return $user instanceof User ? $user : $this->byStoredSubject($sub);
    }

    private function byStoredSubject(string $sub): ?User
    {
        $sql = "SELECT BID FROM BUSER WHERE JSON_UNQUOTE(JSON_EXTRACT(BUSERDETAILS, '$.oidc_sub')) = :sub LIMIT 1";

        try {
            $stmt = $this->connection->prepare($sql);
            $stmt->bindValue('sub', $sub);
            $row = $stmt->executeQuery()->fetchAssociative();
            $user = $row && isset($row['BID']) ? $this->users->find($row['BID']) : null;
            if ($user instanceof User && $sub === ($user->getUserDetails()['oidc_sub'] ?? null)) {
                return $user;
            }
        } catch (\Exception $e) {
            $this->logger->debug('OIDC sub lookup failed', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * The main provider's own account that last signed in under this address
     * or user name. What the sign-in stored decides, not the account's own
     * address: an account made for a user name has a placeholder address,
     * and the provider's address can differ from the one the account keeps.
     *
     * Two accounts under one name mean the name does not say whose it is,
     * and nobody is opened. An account of another sign-in method is never
     * opened this way, and neither is one by an address the provider says
     * is not verified: it is whatever the person typed in.
     *
     * @param array<string, mixed> $claims
     */
    private function byLastSignIn(array $claims, string $claim, string $stored, string $name): ?User
    {
        $verified = filter_var($claims['email_verified'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $accounts = array_values(array_filter(
            $this->users->findByOidcSignInName($stored, $name),
            static function (User $user) use ($stored, $name): bool {
                $signedInAs = $user->getUserDetails()[$stored] ?? null;

                return is_string($signedInAs) && mb_strtolower($signedInAs) === mb_strtolower($name);
            },
        ));
        $user = 1 === count($accounts) ? $this->mainOnly($accounts[0]) : null;
        if (null === $user || OidcProvider::MAIN_KEY !== $user->getProviderId() || ('email' === $claim && false === $verified)) {
            $this->logger->warning('OIDC token without a subject names no account it may open', [
                'claim' => $claim,
                'accounts' => count($accounts),
            ]);

            return null;
        }

        return $user;
    }

    private function mainOnly(?User $user): ?User
    {
        return null !== $user && null === $user->getOidcPartner() ? $user : null;
    }
}
