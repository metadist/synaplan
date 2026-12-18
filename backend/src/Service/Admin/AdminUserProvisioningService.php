<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\ApiKey;
use App\Entity\ExternalIdentity;
use App\Entity\PlatformInstance;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Model\AccountOrigin;
use App\Repository\ApiKeyRepository;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\ApiKey\ApiKeyInput;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Iam\UserLifecycleService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Programmatic user provisioning for trusted integrations (Nextcloud,
 * ownCloud, …) driven by an admin API key.
 *
 * An external system maps its own users into Synaplan by an
 * (external_source, external_id) pair — e.g. source="nextcloud",
 * external_id="<instance-id>:<nc-uid>". Provisioning is idempotent on that
 * pair: calling it twice for the same identity returns the same Synaplan user.
 *
 * With the instance credential the row is canonical: (client, platform
 * instance, bare uid), mode provision, and the minted key is bound to it.
 * Without the credential the legacy shape is unchanged. An adopted person
 * is found through their user details and is not given a second row.
 */
final class AdminUserProvisioningService
{
    public const PROVIDER_ID = 'external';

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly ApiKeyRepository $apiKeyRepository,
        private readonly EntityManagerInterface $em,
        private readonly UserLifecycleService $userLifecycleService,
        private readonly LoggerInterface $logger,
        private readonly ExternalIdentityRepository $externalIdentityRepository,
        private readonly PremiumFeatureGate $premiumFeatureGate,
    ) {
    }

    /**
     * Find a user previously provisioned for the given external identity.
     */
    public function findByExternalIdentity(string $source, string $externalId): ?User
    {
        $source = trim($source);
        $externalId = trim($externalId);
        if ('' === $source || '' === $externalId) {
            return null;
        }

        $identity = $this->externalIdentityRepository->findOneByTriple($source, '', $externalId);
        if (null !== $identity) {
            $user = $this->userRepository->find($identity->getUserId());
            if ($user instanceof User) {
                return $user;
            }
        }

        // JSON fallback for rows written before BEXTERNALIDENTITIES existed.
        $qb = $this->userRepository->createQueryBuilder('u');
        $qb->where('u.userDetails LIKE :src')
            ->andWhere('u.userDetails LIKE :ext')
            ->setParameter('src', '%"external_source":"'.$this->escapeLike($source).'"%')
            ->setParameter('ext', '%"external_id":"'.$this->escapeLike($externalId).'"%')
            ->setMaxResults(1);

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Idempotently create (or fetch) a Synaplan user for an external identity.
     *
     * When $plainPassword is given, the new account can additionally sign in
     * via the regular email/password login (used e.g. by E2E test setup to
     * provision ready-to-use users without the email verification roundtrip).
     * The password is only set at creation time — an idempotent hit never
     * overwrites credentials.
     *
     * @return array{user: User, created: bool}
     */
    public function provision(
        string $source,
        string $externalId,
        string $email,
        ?string $displayName = null,
        string $level = 'NEW',
        ?string $plainPassword = null,
        ?PlatformInstance $instance = null,
    ): array {
        $source = trim($source);
        $externalId = trim($externalId);
        $email = trim($email);
        $level = strtoupper(trim($level));

        if ('' === $source || '' === $externalId) {
            throw new \InvalidArgumentException('source and external_id are required');
        }
        if ('' === $email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('A valid email is required');
        }
        // An integration never assigns ADMIN or ANONYMOUS.
        if (!in_array($level, AccountLevel::ASSIGNABLE, true)) {
            throw new \InvalidArgumentException('level must be one of: '.implode(', ', AccountLevel::ASSIGNABLE));
        }
        if (null !== $plainPassword && strlen($plainPassword) < 8) {
            throw new \InvalidArgumentException('password must be at least 8 characters');
        }
        if (null !== $instance && $source !== $instance->getClient()) {
            throw new \InvalidArgumentException('source does not match this cloud.');
        }

        $existing = null !== $instance
            ? $this->findForInstance($instance, $externalId)
            : $this->findByExternalIdentity($source, $externalId);
        if (null !== $existing) {
            $this->syncDetails($existing, $email, $displayName);
            $this->rememberIdentity($existing, $source, $externalId, $instance);
            $this->em->flush();

            return ['user' => $existing, 'created' => false];
        }

        // Guard against hijacking an email that already belongs to a different
        // account (local/google/keycloak/…). Mirrors OIDC strict isolation.
        $byEmail = $this->userRepository->findOneBy(['mail' => $email]);
        if (null !== $byEmail) {
            throw new UserProvisioningConflictException(sprintf('Email "%s" already belongs to a Synaplan account created via "%s". Refusing to attach the external identity.', $email, $byEmail->getProviderId() ?: 'unknown'));
        }

        $user = $this->userLifecycleService->createUser(
            email: $email,
            plainPassword: $plainPassword,
            providerId: self::PROVIDER_ID,
            userLevel: $level,
            emailVerified: true,
            userDetails: [
                'external_source' => $source,
                'external_id' => $externalId,
                'display_name' => $displayName ?? '',
                'provisioned_at' => (new \DateTime())->format('Y-m-d H:i:s'),
            ],
            origin: AccountOrigin::Provisioned,
            originRef: $source,
        );

        $this->rememberIdentity($user, $source, $externalId, $instance);

        $this->logger->info('Provisioned external user', [
            'user_id' => $user->getId(),
            'source' => $source,
            'external_id' => $externalId,
        ]);

        return ['user' => $user, 'created' => true];
    }

    /**
     * Canonical row when the call carries the instance credential. Otherwise
     * the legacy row, unless this person was already adopted.
     */
    private function rememberIdentity(User $user, string $source, string $externalId, ?PlatformInstance $instance): void
    {
        $userId = (int) $user->getId();
        if (null !== $instance) {
            $this->writeCanonical($userId, $instance, $externalId);

            return;
        }

        if (null !== $this->externalIdentityRepository->findCanonicalForUserSource($userId, $source)) {
            return;
        }

        $this->externalIdentityRepository->upsert(
            $userId,
            $source,
            $externalId,
            '',
            null,
            ExternalIdentity::MODE_PROVISION,
        );
    }

    private function writeCanonical(int $userId, PlatformInstance $instance, string $uid): void
    {
        $source = $instance->getClient();
        $instanceId = $instance->getInstanceId();
        $canonical = $this->externalIdentityRepository->findOneByTriple($source, $instanceId, $uid);
        if ($canonical instanceof ExternalIdentity) {
            if ($canonical->getUserId() !== $userId) {
                throw new UserProvisioningConflictException('This person already has a Synaplan account on this cloud.');
            }
            if (null === $canonical->getMode()) {
                $canonical->setMode(ExternalIdentity::MODE_PROVISION);
            }

            return;
        }

        foreach ($this->legacyIds($instance, $uid) as $legacyId) {
            $legacy = $this->externalIdentityRepository->findOneByTriple($source, '', $legacyId);
            if ($legacy instanceof ExternalIdentity && $legacy->getUserId() === $userId) {
                $legacy->setInstanceId($instanceId);
                $legacy->setExternalId($uid);
                $legacy->setMode(ExternalIdentity::MODE_PROVISION);

                return;
            }
        }

        $this->externalIdentityRepository->upsert(
            $userId,
            $source,
            $uid,
            $instanceId,
            null,
            ExternalIdentity::MODE_PROVISION,
        );
    }

    private function findForInstance(PlatformInstance $instance, string $uid): ?User
    {
        $source = $instance->getClient();
        $canonical = $this->externalIdentityRepository->findOneByTriple($source, $instance->getInstanceId(), $uid);
        if ($canonical instanceof ExternalIdentity) {
            return $this->userOf($canonical->getUserId());
        }

        foreach ($this->legacyIds($instance, $uid) as $legacyId) {
            $legacy = $this->externalIdentityRepository->findOneByTriple($source, '', $legacyId);
            if ($legacy instanceof ExternalIdentity) {
                $user = $this->userOf($legacy->getUserId());
                if ($user instanceof User) {
                    return $user;
                }
            }

            if ($this->isServerScopedLegacyId($legacyId)) {
                $byDetails = $this->findByExternalIdentity($source, $legacyId);
                if ($byDetails instanceof User) {
                    return $byDetails;
                }
            }
        }

        return null;
    }

    private function isServerScopedLegacyId(string $legacyId): bool
    {
        return str_contains($legacyId, ':');
    }

    /**
     * @return list<string>
     */
    private function legacyIds(PlatformInstance $instance, string $uid): array
    {
        $ids = [];
        $serverId = trim((string) ($instance->getServerId() ?? ''));
        if ('' !== $serverId) {
            $ids[] = $serverId.':'.$uid;
        }
        $ids[] = $uid;

        return $ids;
    }

    private function userOf(int $userId): ?User
    {
        $user = $this->userRepository->find($userId);

        return $user instanceof User ? $user : null;
    }

    /**
     * Mint a fresh per-user API key on behalf of a user. The plaintext key is
     * returned ONCE — the caller must store it; only a prefix is persisted for
     * display.
     *
     * @param array<mixed> $scopes known scopes, at least one
     *
     * @return array{entity: ApiKey, plainKey: string}
     *
     * @throws \App\Exception\InvalidApiKeyInputException when the name or scopes are invalid
     */
    public function mintApiKeyForUser(User $user, string $name, array $scopes, ?PlatformInstance $instance = null): array
    {
        $plainKey = 'sk_'.bin2hex(random_bytes(29));

        $apiKey = new ApiKey();
        $apiKey->setOwner($user);
        $apiKey->setKey($plainKey);
        $apiKey->setName(ApiKeyInput::name('' !== trim($name) ? $name : 'external-integration'));
        $apiKey->setStatus('active');
        // The partner names what the key may do; there is no full-access default.
        $apiKey->setScopes(ApiKeyInput::scopes(array_values($scopes)));

        if (null !== $instance) {
            $this->requireIdentityOnInstance($user, $instance);
        }

        $this->premiumFeatureGate->assertApiKeysAllowed($user);

        $this->em->wrapInTransaction(function () use ($apiKey, $user, $instance): void {
            $this->apiKeyRepository->save($apiKey, false);
            $this->em->flush();
            if (null !== $instance) {
                $this->bindMintedKey($user, $apiKey, $instance, false);
            }
            $this->em->flush();
        });

        $this->logger->info('Minted API key on behalf of user', [
            'user_id' => $user->getId(),
            'key_id' => $apiKey->getId(),
            'scopes' => $apiKey->getScopes(),
        ]);

        return ['entity' => $apiKey, 'plainKey' => $plainKey];
    }

    private function requireIdentityOnInstance(User $user, PlatformInstance $instance): void
    {
        $rows = $this->externalIdentityRepository->findForUserOnInstance(
            (int) $user->getId(),
            $instance->getClient(),
            $instance->getInstanceId(),
        );
        if (!($rows[0] ?? null) instanceof ExternalIdentity) {
            throw new \InvalidArgumentException('This user has no identity on this cloud.');
        }
    }

    private function bindMintedKey(User $user, ApiKey $apiKey, PlatformInstance $instance, bool $flush = true): void
    {
        $keyId = $apiKey->getId();
        if (null === $keyId) {
            throw new \LogicException('Minted key has no id.');
        }

        $rows = $this->externalIdentityRepository->findForUserOnInstance(
            (int) $user->getId(),
            $instance->getClient(),
            $instance->getInstanceId(),
        );
        $row = $rows[0] ?? null;
        if (!$row instanceof ExternalIdentity) {
            throw new \InvalidArgumentException('This user has no identity on this cloud.');
        }

        $row->setApiKeyId($keyId);
        if (null === $row->getMode()) {
            $row->setMode(ExternalIdentity::MODE_PROVISION);
        }
        if ($flush) {
            $this->em->flush();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeUser(User $user): array
    {
        $details = $user->getUserDetails();

        return [
            'id' => $user->getId(),
            'email' => $user->getMail(),
            'level' => $user->getUserLevel(),
            'providerId' => $user->getProviderId(),
            'external_source' => $details['external_source'] ?? null,
            'external_id' => $details['external_id'] ?? null,
            'display_name' => $details['display_name'] ?? null,
            'created' => $user->getCreated(),
            'isAdmin' => $user->isAdmin(),
        ];
    }

    private function syncDetails(User $user, string $email, ?string $displayName): void
    {
        $details = $user->getUserDetails();
        $changed = false;

        // Only update the email if it is still free — never silently move it
        // onto another existing account.
        if ('' !== $email && $email !== $user->getMail()) {
            $other = $this->userRepository->findOneBy(['mail' => $email]);
            if (null === $other) {
                $user->setMail($email);
                $changed = true;
            }
        }

        if (null !== $displayName && ($details['display_name'] ?? null) !== $displayName) {
            $details['display_name'] = $displayName;
            $user->setUserDetails($details);
            $changed = true;
        }

        if ($changed) {
            $this->logger->info('Synced provisioned user details', ['user_id' => $user->getId()]);
        }
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '%_"\\');
    }
}
