<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\ExternalIdentity;
use App\Entity\User;
use App\Model\AccountOrigin;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Security\AccountAccess;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Iam\DirectoryGroupSync;
use App\Service\Iam\Partner\PartnerPaidPlan;
use App\Service\Iam\Partner\PartnerSignInDoor;
use App\Service\ModelConfigService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The account a person signs in to through a sign-in partner.
 *
 * The rules are fixed (plan decision D3), unlike the main provider's:
 *
 * - The partner's issuer and the token's subject are the account. Nothing
 *   else finds one: no email, no user name, no legacy `oidc_sub`.
 * - An email that already belongs to an account, of any kind, refuses a
 *   new account with the generic answer, so the answer never says that the
 *   address exists. The existing account is not touched.
 * - A partner's roles never make an ADMIN; they are not read at all.
 * - The address is the token's email. It counts as verified only when
 *   `email_verified` is true; without the claim it is stored unverified,
 *   until a later sign-in states it verified for the same address. Nothing
 *   takes a verification back. Without an email, or with `email_verified`
 *   false, the address is a placeholder that no other partner can produce.
 * - A new account needs the partner's `provisioning` and a sign-up that is
 *   not paused (`SIGNUP_PAUSED`). An existing account signs in either way.
 *   Like the main provider, a partner does not read `REGISTRATION_ENABLED`:
 *   the operator chose the partner, so self-sign-up does not apply.
 * - Groups come only from the partner's `groupsClaim`, under its issuer.
 * - The account is the partner's customer in the partner registry
 *   ({@see PartnerSignInDoor}); a paused partner makes no new account.
 * - A new account and the link of its identity are written together: a
 *   link that fails leaves no account behind, and of two first sign-ins of
 *   the same person the second signs in to the account the first made.
 *
 * A partner's account has the provider `keycloak`, so it counts as managed
 * by its sign-in, the origin `partner` with the slug, the marker
 * `oidc_partner` in its details and no `oidc_sub`, `oidc_email` or
 * `oidc_username`: the main provider's lookups never reach it.
 */
final readonly class OidcPartnerAccounts
{
    public const PLACEHOLDER_DOMAIN = 'oidc.invalid';

    /** The length of `BUSER.BMAIL`; a longer address takes the placeholder. */
    private const MAIL_MAX_LENGTH = 128;

    /** The length of `BEXTERNALIDENTITIES.BSOURCE` and `.BEXTERNALID`. */
    private const IDENTITY_MAX_LENGTH = 191;

    public function __construct(
        private UserRepository $users,
        private EntityManagerInterface $em,
        private ExternalIdentityRepository $identities,
        private ModelConfigService $modelConfig,
        private DirectoryGroupSync $groups,
        private SignupPauseSwitch $signupPause,
        private LoggerInterface $logger,
        private PartnerSignInDoor $partnerDoor,
        private PartnerPaidPlan $paidPlan,
    ) {
    }

    /**
     * @param array<string, mixed> $claims claims of a token the partner's issuer signed
     *
     * @throws OidcAccessDeniedException when no account may be made, or the account is not the partner's
     */
    public function signIn(OidcProvider $partner, array $claims, ?string $signupLanguage = null): User
    {
        $slug = $partner->slug;
        $issuer = $partner->client->issuer;
        $sub = $claims['sub'] ?? null;
        if (null === $slug || null === $issuer || !is_string($sub) || '' === $sub) {
            throw new \RuntimeException('A partner sign-in needs a partner and a subject.');
        }

        $source = 'oidc:'.$issuer;
        if (mb_strlen($source) > self::IDENTITY_MAX_LENGTH || mb_strlen($sub) > self::IDENTITY_MAX_LENGTH) {
            // Neither could be stored as the account's key, so no account is made.
            $this->logger->error('Partner sign-in refused: the issuer or the subject is longer than an identity can hold', [
                'provider' => $partner->key,
                'subject_length' => mb_strlen($sub),
            ]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::SubjectCollision);
        }
        $identity = $this->identity($partner, $source, $sub);
        $user = null === $identity ? null : $this->users->find($identity->getUserId());
        if (null === $identity || !$user instanceof User) {
            $identity = $this->firstSignIn($partner, $source, $sub, $claims, $signupLanguage);
            $user = $this->users->find($identity->getUserId());
            if (!$user instanceof User) {
                throw new \RuntimeException('The account of a partner identity could not be read.');
            }
        }

        if ($slug !== $user->getOidcPartner()) {
            // The issuer's subject is linked to an account the partner does
            // not manage, for example from when this issuer was the main
            // provider. Adopting it would hand that account to the partner.
            $this->logger->warning('Partner sign-in refused: the subject is linked to an account the partner does not manage', [
                'provider' => $partner->key,
                'user_id' => $user->getId(),
            ]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::EmailInUse);
        }
        if (null !== AccountAccess::signIn($user)) {
            return $user;
        }

        $this->refreshDetails($user, $claims);
        self::confirmAddress($user, $claims);
        $identity->touchLastSeen();
        $this->em->flush();

        try {
            $this->groups->syncPartner($user, $claims, $partner);
        } catch (\Throwable $e) {
            $this->logger->error('Partner directory group sync failed; sign-in continues without group changes', [
                'provider' => $partner->key,
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }
        if (!$this->partnerDoor->entered($partner, $user, $claims)) {
            $this->logger->error('Partner sign-in refused: a manager role the token no longer carries could not be ended', [
                'provider' => $partner->key,
                'user_id' => $user->getId(),
            ]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::ManagerRoleNotEnded);
        }
        $this->applyPlan($partner, $user, $claims);

        return $user;
    }

    /**
     * The level and the address of a partner that pays for its people. A
     * failure leaves the account as it was and never refuses the sign-in:
     * the next one applies the entry again.
     *
     * @param array<string, mixed> $claims
     */
    private function applyPlan(OidcProvider $partner, User $user, array $claims): void
    {
        try {
            $this->paidPlan->signedIn($partner, $user, $claims);
        } catch (\Throwable $e) {
            $this->logger->error('Partner plan could not be applied; sign-in continues with the account as it was', [
                'provider' => $partner->key,
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * The identity of the issuer's subject, if one is linked. The identity
     * key ignores case, so a row that differs from the token in any byte is
     * another subject's: the sign-in is refused, nothing is linked.
     *
     * @throws OidcAccessDeniedException
     */
    private function identity(OidcProvider $partner, string $source, string $sub): ?ExternalIdentity
    {
        $identity = $this->identities->findOneByTriple($source, '', $sub);
        if (null !== $identity && ($source !== $identity->getSource() || $sub !== $identity->getExternalId())) {
            $this->logger->warning('Partner sign-in refused: the subject differs from a linked subject only in case', [
                'provider' => $partner->key,
                'user_id' => $identity->getUserId(),
            ]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::SubjectCollision);
        }

        return $identity;
    }

    /**
     * A first sign-in, one at a time per subject. Two that overlap (a double
     * click, two tabs) would both miss the identity, and the second would
     * then meet the first one's email or its unique key. Under the lock the
     * identity is read again, so the second joins the first one's account.
     *
     * @param array<string, mixed> $claims
     *
     * @throws OidcAccessDeniedException
     */
    private function firstSignIn(OidcProvider $partner, string $source, string $sub, array $claims, ?string $signupLanguage): ExternalIdentity
    {
        $held = $this->identities->holdSubject($source, $sub);
        if (!$held) {
            $this->logger->warning('Partner first sign-in runs without its lock', ['provider' => $partner->key]);
        }
        try {
            $identity = $this->identity($partner, $source, $sub);
            if (null !== $identity && $this->users->find($identity->getUserId()) instanceof User) {
                return $this->raceWinner($partner, $source, $sub);
            }

            return $this->createLinked($partner, $source, $sub, $identity, $claims, $signupLanguage);
        } finally {
            if ($held) {
                $this->identities->releaseSubject($source, $sub);
            }
        }
    }

    /**
     * A new account and the link of its identity, in one transaction. When
     * another first sign-in of the same person linked the identity first,
     * this account is rolled back and the winner's identity is returned. An
     * identity whose account is gone moves to the new account.
     *
     * @param array<string, mixed> $claims
     *
     * @throws OidcAccessDeniedException
     */
    private function createLinked(OidcProvider $partner, string $source, string $sub, ?ExternalIdentity $orphan, array $claims, ?string $signupLanguage): ExternalIdentity
    {
        $user = $this->newAccount($partner, $claims, $signupLanguage);

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $open = true;
        try {
            // Asked again, now with the partner's row held until the account
            // is stored: a pause that commits first refuses this account.
            $this->admit($partner);
            $this->em->persist($user);
            $this->em->flush();
            if ($orphan instanceof ExternalIdentity) {
                $orphan->setUserId((int) $user->getId());
                $this->em->flush();
            }
            $identity = $orphan ?? $this->identities->insertIfAbsent((int) $user->getId(), $source, $sub);
            if (null === $identity) {
                $connection->rollBack();
                $open = false;
                $this->em->detach($user);

                return $this->raceWinner($partner, $source, $sub);
            }
            $connection->commit();
            $open = false;
        } finally {
            if ($open) {
                $connection->rollBack();
                if ($this->em->isOpen() && $this->em->contains($user)) {
                    $this->em->detach($user);
                }
            }
        }

        $this->modelConfig->initializeNewUserDefaults((int) $user->getId());
        $this->logger->info('Account created through a sign-in partner', [
            'provider' => $partner->key,
            'user_id' => $user->getId(),
        ]);

        return $identity;
    }

    /**
     * @throws OidcAccessDeniedException
     */
    private function raceWinner(OidcProvider $partner, string $source, string $sub): ExternalIdentity
    {
        $winner = $this->identity($partner, $source, $sub);
        if (null === $winner) {
            throw new \RuntimeException('A partner identity was taken but cannot be read back.');
        }
        $this->logger->info('Partner sign-in joined the account another first sign-in made', ['provider' => $partner->key]);

        return $winner;
    }

    /**
     * The account a first sign-in makes, not yet stored.
     *
     * @param array<string, mixed> $claims
     *
     * @throws OidcAccessDeniedException
     */
    private function newAccount(OidcProvider $partner, array $claims, ?string $signupLanguage): User
    {
        if (!$partner->provisioning) {
            $this->logger->info('Partner sign-in refused: the partner creates no accounts', ['provider' => $partner->key]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::ProvisioningDisabled);
        }
        if ($this->signupPause->isPaused()) {
            $this->logger->info('Partner sign-in refused: sign-up is paused', ['provider' => $partner->key]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::SignupPaused);
        }
        $this->admit($partner);

        [$mail, $verified] = $this->address($partner, $claims);
        if (null !== $this->users->findOneBy(['mail' => $mail])) {
            $this->logger->warning('Partner sign-in refused: the email belongs to another account', ['provider' => $partner->key]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::EmailInUse);
        }

        $user = new User();
        $user->setMail($mail);
        $user->setType('WEB');
        $user->setProviderId(OidcProvider::MAIN_KEY);
        $user->setOrigin(AccountOrigin::Partner, $partner->slug);
        $user->setEmailVerified($verified);
        $user->setCreated(date('Y-m-d H:i:s'));
        $user->setUserDetails(['oidc_partner' => $partner->slug]);
        $user->setPaymentDetails([]);
        $user->applySignupLanguage($signupLanguage);

        return $user;
    }

    /**
     * @throws OidcAccessDeniedException when the partner is paused
     */
    private function admit(OidcProvider $partner): void
    {
        if (!$this->partnerDoor->admitsNewAccount($partner)) {
            $this->logger->info('Partner sign-in refused: the partner is paused and takes no new customer', ['provider' => $partner->key]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::ProvisioningDisabled);
        }
    }

    /**
     * The address of a new account, and whether it counts as verified.
     *
     * @param array<string, mixed> $claims
     *
     * @return array{0: string, 1: bool}
     */
    private function address(OidcProvider $partner, array $claims): array
    {
        $email = $claims['email'] ?? null;
        $stated = array_key_exists('email_verified', $claims)
            ? filter_var($claims['email_verified'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;

        if (is_string($email) && mb_strlen($email) <= self::MAIL_MAX_LENGTH && false !== filter_var($email, FILTER_VALIDATE_EMAIL) && false !== $stated) {
            return [$email, true === $stated];
        }

        $sub = (string) ($claims['sub'] ?? '');

        return [sprintf('p-%s-%s@%s', $partner->slug, substr(hash('sha256', $sub), 0, 16), self::PLACEHOLDER_DOMAIN), false];
    }

    /**
     * A return sign-in that states the stored address verified confirms it.
     * Only that address: another one, or a claim that is not a plain true,
     * changes nothing, and a verified address stays verified.
     *
     * @param array<string, mixed> $claims
     */
    private static function confirmAddress(User $user, array $claims): void
    {
        if ($user->isEmailVerified() || ($claims['email'] ?? null) !== $user->getMail()) {
            return;
        }
        if (true === filter_var($claims['email_verified'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)) {
            $user->setEmailVerified(true);
        }
    }

    /**
     * The name and the time of the sign-in. Never `oidc_sub`, `oidc_email`
     * or `oidc_username`, and never a token.
     *
     * @param array<string, mixed> $claims
     */
    private function refreshDetails(User $user, array $claims): void
    {
        $details = $user->getUserDetails();
        $details['oidc_last_login'] = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        foreach (['given_name' => 'first_name', 'family_name' => 'last_name', 'name' => 'full_name'] as $claim => $field) {
            if (isset($claims[$claim]) && is_string($claims[$claim])) {
                $details[$field] = $claims[$claim];
            }
        }
        $user->setUserDetails($details);
    }
}
