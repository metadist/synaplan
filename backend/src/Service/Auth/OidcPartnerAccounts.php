<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\User;
use App\Model\AccountOrigin;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Security\AccountAccess;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Iam\DirectoryGroupSync;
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
 *   `email_verified` is true; without the claim it is stored unverified.
 *   Without an email, or with `email_verified` false, the address is a
 *   placeholder that no other partner can produce.
 * - A new account needs the partner's `provisioning` and a sign-up that is
 *   not paused (`SIGNUP_PAUSED`). An existing account signs in either way.
 *   Like the main provider, a partner does not read `REGISTRATION_ENABLED`:
 *   the operator chose the partner, so self-sign-up does not apply.
 * - Groups come only from the partner's `groupsClaim`, under its issuer.
 *
 * A partner's account has the provider `keycloak`, so it counts as managed
 * by its sign-in, the origin `partner` with the slug, the marker
 * `oidc_partner` in its details and no `oidc_sub`, `oidc_email` or
 * `oidc_username`: the main provider's lookups never reach it.
 */
final readonly class OidcPartnerAccounts
{
    public const PLACEHOLDER_DOMAIN = 'oidc.invalid';

    public function __construct(
        private UserRepository $users,
        private EntityManagerInterface $em,
        private ExternalIdentityRepository $identities,
        private ModelConfigService $modelConfig,
        private DirectoryGroupSync $groups,
        private SignupPauseSwitch $signupPause,
        private LoggerInterface $logger,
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
        $identity = $this->identities->findOneByTriple($source, '', $sub);
        $user = null === $identity ? null : $this->users->find($identity->getUserId());

        if ($user instanceof User) {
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
        } else {
            $user = $this->create($partner, $claims, $signupLanguage);
        }

        $this->refreshDetails($user, $claims);
        $this->em->persist($user);
        $this->em->flush();
        $this->identities->upsert((int) $user->getId(), $source, $sub);

        try {
            $this->groups->syncPartner($user, $claims, $partner);
        } catch (\Throwable $e) {
            $this->logger->error('Partner directory group sync failed; sign-in continues without group changes', [
                'provider' => $partner->key,
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @throws OidcAccessDeniedException
     */
    private function create(OidcProvider $partner, array $claims, ?string $signupLanguage): User
    {
        if (!$partner->provisioning) {
            $this->logger->info('Partner sign-in refused: the partner creates no accounts', ['provider' => $partner->key]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::ProvisioningDisabled);
        }
        if ($this->signupPause->isPaused()) {
            $this->logger->info('Partner sign-in refused: sign-up is paused', ['provider' => $partner->key]);
            throw new OidcAccessDeniedException(OidcAccessDenialReason::SignupPaused);
        }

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

        $this->em->persist($user);
        $this->em->flush();
        $this->modelConfig->initializeNewUserDefaults((int) $user->getId());

        $this->logger->info('Account created through a sign-in partner', [
            'provider' => $partner->key,
            'user_id' => $user->getId(),
        ]);

        return $user;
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

        if (is_string($email) && false !== filter_var($email, FILTER_VALIDATE_EMAIL) && false !== $stated) {
            return [$email, true === $stated];
        }

        $sub = (string) ($claims['sub'] ?? '');

        return [sprintf('p-%s-%s@%s', $partner->slug, substr(hash('sha256', $sub), 0, 16), self::PLACEHOLDER_DOMAIN), false];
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
