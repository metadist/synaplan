<?php

namespace App\Service;

use App\Entity\ExternalIdentity;
use App\Entity\User;
use App\Model\AccountOrigin;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Security\AccountAccess;
use App\Service\Auth\OidcAccessDenialReason;
use App\Service\Auth\OidcAccessDeniedException;
use App\Service\Auth\OidcAccessPolicy;
use App\Service\Auth\OidcClaimResolver;
use App\Service\Auth\OidcFirstSignInLock;
use App\Service\Auth\Provider\OidcProviders;
use App\Service\Iam\DirectoryGroupSync;
use App\Service\Iam\LevelGrantService;
use App\Service\Iam\LevelGrantSource;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Shared OIDC user provisioning service.
 *
 * Finds or creates Synaplan users from OIDC claims. Used by both
 * the Keycloak browser login flow and the OIDC bearer token authenticator.
 */
class OidcUserService
{
    /** @var array<string> */
    private array $adminRoleNames;

    /** @var array<array<string>> */
    private array $roleClaimPaths;

    private ?LevelGrantService $levelGrantService = null;

    private ?OidcFirstSignInLock $firstSignInLock = null;

    public function __construct(
        private UserRepository $userRepository,
        private EntityManagerInterface $em,
        private ModelConfigService $modelConfigService,
        private LoggerInterface $logger,
        private ExternalIdentityRepository $externalIdentityRepository,
        private OidcClaimResolver $claimResolver,
        private DirectoryGroupSync $directoryGroupSync,
        private OidcAccessPolicy $accessPolicy,
        string $oidcAdminRoles,
        string $oidcRoleClaims,
        private OidcProviders $providers,
    ) {
        $this->adminRoleNames = array_map('strtolower', array_map('trim', explode(',', $oidcAdminRoles)));
        $this->roleClaimPaths = $this->claimResolver->paths($oidcRoleClaims, $this->providers->main()?->client->id ?? '');
    }

    /**
     * Setter so this class does not grow a constructor argument. The
     * constructor is already at the size limit.
     */
    #[Required]
    public function setLevelGrants(LevelGrantService $levelGrants): void
    {
        $this->levelGrantService = $levelGrants;
    }

    /** A setter for the same reason as {@see setLevelGrants()}. */
    #[Required]
    public function setFirstSignInLock(OidcFirstSignInLock $firstSignInLock): void
    {
        $this->firstSignInLock = $firstSignInLock;
    }

    /**
     * Find or create a user from OIDC claims, sync roles, persist.
     *
     * A subject without a link signs in for the first time, or another
     * request is writing its account right now: the link comes after the
     * account and its roles. It waits its turn and looks again.
     *
     * @param array<string, mixed> $claims         OIDC token/userinfo claims
     * @param string|null          $refreshToken   Keycloak refresh token (only set during browser login)
     * @param string|null          $signupLanguage UI language for a brand-new account (de, en, es, fr, tr)
     *
     * @throws OidcAccessDeniedException when no account exists and OIDC provisioning is turned off,
     *                                   an unknown subject names an account by an unverified mail address,
     *                                   or the subject is linked to an account a sign-in partner manages
     */
    public function findOrCreateFromClaims(array $claims, ?string $refreshToken = null, ?string $signupLanguage = null): User
    {
        $sub = $claims['sub'] ?? null;
        if (!$sub) {
            throw new \RuntimeException('OIDC claims missing subject (sub)');
        }

        $identity = $this->linkedIdentity($claims);
        if (null !== $identity || !is_string($sub)) {
            return $this->signIn($this->findAccount($claims, $identity), $claims, $refreshToken, $signupLanguage);
        }

        $lock = $this->firstSignInLock ?? throw new \LogicException('The first sign-in lock is not wired.');

        return $lock->run($this->oidcSource($claims), $sub, fn (): User => $this->signIn(
            $this->findAccount($claims, $this->linkedIdentity($claims)),
            $claims,
            $refreshToken,
            $signupLanguage,
        ));
    }

    /**
     * The account these claims sign in to, if there is one.
     *
     * @param array<string, mixed> $claims
     *
     * @throws OidcAccessDeniedException
     */
    private function findAccount(array $claims, ?ExternalIdentity $identity): ?User
    {
        return $this->findBySub($claims, $identity) ?? $this->findByVerifiedEmail($claims);
    }

    /**
     * Sign in to the account, or to a new one when there is none.
     *
     * @param array<string, mixed> $claims
     *
     * @throws OidcAccessDeniedException
     */
    private function signIn(?User $user, array $claims, ?string $refreshToken, ?string $signupLanguage): User
    {
        $sub = $claims['sub'];
        $email = $claims['email'] ?? null;
        $username = $claims['preferred_username'] ?? null;
        $isNewUser = false;

        if ($user) {
            // Strict isolation for enterprise users: if an email is already registered
            // via Google/GitHub/Local, or belongs to an account a sign-in partner
            // manages, we DO NOT merge it with a login of the main provider.
            if ('keycloak' !== $user->getProviderId() || null !== $user->getOidcPartner()) {
                $this->logger->warning('OIDC login attempt for email registered to different provider', [
                    'email' => $email,
                    'existing_provider' => $user->getProviderId(),
                    'existing_partner' => $user->getOidcPartner(),
                ]);
                throw new CustomUserMessageAuthenticationException('Authentication failed.');
            }

            if (null !== AccountAccess::signIn($user)) {
                return $user;
            }

            $this->logger->info('Existing user logging in via OIDC', [
                'user_id' => $user->getId(),
                'original_provider' => $user->getProviderId(),
            ]);
        } else {
            $this->accessPolicy->assertProvisioningAllowed($claims, 'provisioning');

            $isNewUser = true;
            $user = new User();
            $user->setMail($email ?? $username.'@keycloak.local');
            $user->setType('WEB');
            $user->setProviderId('keycloak');
            $user->setOrigin(AccountOrigin::Oidc, $this->issuer($claims));
            $user->setEmailVerified(true);
            $user->setCreated(date('Y-m-d H:i:s'));
            $user->setUserDetails([]);
            $user->setPaymentDetails([]);

            $this->logger->info('Creating new user from OIDC claims', [
                'email' => $email,
                'sub' => $sub,
            ]);
        }

        $this->updateUserDetails($user, $claims, $refreshToken);
        if ($isNewUser) {
            $user->applySignupLanguage($signupLanguage);
        } else {
            $this->syncRoles($user, $claims);
        }

        $this->em->persist($user);
        $this->em->flush();
        if ($isNewUser) {
            // The directory grant needs an id. Syncing before the first flush
            // would keep it in memory and lose it.
            $this->syncRoles($user, $claims);
        }
        $linked = $this->linkedIdentity($claims);
        $lastSeen = $linked?->getLastSeen() ?? 0;
        $this->upsertExternalIdentity($user, $claims, $linked);
        if ($this->directoryGroupSync->shouldRun($user, $refreshToken, $lastSeen)) {
            // Group reconciliation is best-effort: a malformed claim or a
            // transient write failure must not turn a valid login into an error.
            try {
                $this->directoryGroupSync->sync($user, $claims);
            } catch (\Throwable $e) {
                $this->logger->error('Directory group sync failed; login continues without group changes', [
                    'user_id' => $user->getId(),
                    'exception' => $e,
                ]);
            }
        }

        if ($isNewUser) {
            $this->modelConfigService->initializeNewUserDefaults($user->getId());
        }

        return $user;
    }

    private function syncRoles(User $user, array $claims): void
    {
        $oidcRoles = $this->claimResolver->roleValues($claims, $this->roleClaimPaths);

        $userDetails = $user->getUserDetails();
        $hadRoles = !empty($userDetails['oidc_roles']);
        if (empty($oidcRoles) && !$hadRoles) {
            return;
        }

        $grants = $this->levelGrantService;
        if (!$grants instanceof LevelGrantService) {
            throw new \LogicException('Level grants are not wired.');
        }

        $wasAdmin = 'ADMIN' === $user->getUserLevel();
        $hasAdmin = !empty(array_intersect(array_map('strtolower', $oidcRoles), $this->adminRoleNames));
        if ($hasAdmin) {
            $grants->replace($user, LevelGrantSource::DIRECTORY, 'ADMIN', null, null);
        } else {
            // Reconcile grants before overwriting oidc_roles so an unmigrated
            // directory admin is reconstructed from their previous oidc_roles
            // rather than mistaken for a bootstrap admin.
            $grants->remove($user, LevelGrantSource::DIRECTORY);
        }

        $userDetails = $user->getUserDetails();
        $userDetails['oidc_roles'] = $oidcRoles;
        $user->setUserDetails($userDetails);
        if ($this->em->contains($user)) {
            $this->em->flush();
        }
        if (!$wasAdmin && 'ADMIN' === $user->getUserLevel()) {
            $this->logger->info('User promoted to ADMIN via OIDC role', [
                'user_id' => $user->getId(),
                'oidc_roles' => $oidcRoles,
            ]);
        } elseif ($wasAdmin && 'ADMIN' !== $user->getUserLevel()) {
            $this->logger->info('User demoted from ADMIN — OIDC roles no longer include admin', [
                'user_id' => $user->getId(),
                'oidc_roles' => $oidcRoles,
            ]);
        }
    }

    /**
     * The account already linked to this identity-provider subject.
     * Unknown subjects are not created.
     */
    public function findExistingBySubject(string $sub): ?User
    {
        $claims = ['sub' => $sub];

        return $this->findBySub($claims, $this->linkedIdentity($claims));
    }

    /**
     * Resolve by the configured issuer first so a colliding `sub` from another
     * IdP cannot log into the wrong local account. Legacy JSON `oidc_sub` is
     * the fallback for rows written before BEXTERNALIDENTITIES existed. An
     * account a sign-in partner manages is never found here: only its
     * partner's issuer reaches it. A subject linked to such an account
     * refuses the sign-in, so no account is made for it and its link stays
     * with the partner. The identity key ignores case and accents, so that
     * link can be another issuer's.
     *
     * @param array<string, mixed>  $claims
     * @param ExternalIdentity|null $identity what the subject is linked to
     *
     * @throws OidcAccessDeniedException when the subject is linked to an account a sign-in partner manages
     */
    private function findBySub(array $claims, ?ExternalIdentity $identity): ?User
    {
        $sub = $claims['sub'] ?? null;
        if (!is_string($sub) || '' === $sub) {
            return null;
        }

        if (null !== $identity) {
            $user = $this->userRepository->find($identity->getUserId());
            if ($user instanceof User && null !== $user->getOidcPartner()) {
                $this->logger->warning('OIDC sign-in refused: the subject is linked to an account a sign-in partner manages', [
                    'user_id' => $user->getId(),
                ]);
                throw new OidcAccessDeniedException(OidcAccessDenialReason::SubjectCollision);
            }
            if ($user instanceof User) {
                return $user;
            }
        }

        $user = $this->userRepository->findByLegacyOidcSub($sub);
        if (!$user instanceof User || null !== $user->getOidcPartner()) {
            return null;
        }
        $stored = $user->getUserDetails()['oidc_sub'] ?? null;

        return is_string($stored) && $stored === $sub ? $user : null;
    }

    /**
     * Links the subject to the account. A link that belongs to an account a
     * sign-in partner manages is never moved: the identity key ignores case
     * and accents, so it can be another issuer's.
     *
     * @param array<string, mixed> $claims
     */
    private function upsertExternalIdentity(User $user, array $claims, ?ExternalIdentity $linked): void
    {
        $userId = $user->getId();
        $sub = $claims['sub'] ?? null;
        if (null === $userId || !is_string($sub) || '' === $sub) {
            return;
        }

        $source = $this->oidcSource($claims);
        if (null !== $linked && $linked->getUserId() !== (int) $userId
            && null !== $this->userRepository->find($linked->getUserId())?->getOidcPartner()) {
            $this->logger->warning('OIDC identity link kept: it belongs to an account a sign-in partner manages', [
                'user_id' => $userId,
            ]);

            return;
        }

        $this->externalIdentityRepository->upsert((int) $userId, $source, $sub);
    }

    /**
     * The identity the subject is linked to now.
     *
     * @param array<string, mixed> $claims
     */
    private function linkedIdentity(array $claims): ?ExternalIdentity
    {
        $sub = $claims['sub'] ?? null;
        if (!is_string($sub) || '' === $sub) {
            return null;
        }

        return $this->externalIdentityRepository->findOneByTriple($this->oidcSource($claims), '', $sub);
    }

    private function oidcSource(array $claims): string
    {
        return 'oidc:'.$this->issuer($claims);
    }

    /**
     * The token's issuer, else the main provider's discovery address.
     *
     * @param array<string, mixed> $claims
     */
    private function issuer(array $claims): string
    {
        return $this->claimResolver->issuer($claims, $this->providers->main()?->client->discoveryUrl ?? '');
    }

    /**
     * The account an unknown subject signs in to by its mail address: an
     * identity provider recreates an account with a new `sub`, or the row
     * predates the subject lookup. Refused when the provider says the
     * address is not verified, since then it is whatever the person typed
     * in, possibly someone else's. A provider that sends no
     * `email_verified` at all is trusted as before.
     *
     * @param array<string, mixed> $claims
     *
     * @throws OidcAccessDeniedException
     */
    private function findByVerifiedEmail(array $claims): ?User
    {
        $email = $claims['email'] ?? null;
        $user = $this->findByEmail(is_string($email) ? $email : null);
        if (!$user instanceof User) {
            return null;
        }
        $verified = filter_var($claims['email_verified'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (false === $verified) {
            $this->logger->warning('OIDC sign-in by an unverified mail address refused', [
                'user_id' => $user->getId(),
                'sub' => $claims['sub'] ?? null,
            ]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::EmailNotVerified);
        }

        return $user;
    }

    private function findByEmail(?string $email): ?User
    {
        if (!$email) {
            return null;
        }

        return $this->userRepository->findOneBy(['mail' => $email]);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function updateUserDetails(User $user, array $claims, ?string $refreshToken): void
    {
        $userDetails = $user->getUserDetails();
        $userDetails['oidc_sub'] = $claims['sub'];
        $userDetails['oidc_email'] = $claims['email'] ?? null;
        $userDetails['oidc_username'] = $claims['preferred_username'] ?? null;
        $userDetails['oidc_last_login'] = (new \DateTime())->format('Y-m-d H:i:s');

        if (null !== $refreshToken) {
            $userDetails['oidc_refresh_token'] = $refreshToken;
        }

        if (isset($claims['given_name'])) {
            $userDetails['first_name'] = $claims['given_name'];
        }
        if (isset($claims['family_name'])) {
            $userDetails['last_name'] = $claims['family_name'];
        }
        if (isset($claims['name'])) {
            $userDetails['full_name'] = $claims['name'];
        }

        $user->setUserDetails($userDetails);

        $email = $claims['email'] ?? null;
        if (!$user->isEmailVerified() && $email && ($claims['email_verified'] ?? true)) {
            $user->setEmailVerified(true);
        }
    }
}
