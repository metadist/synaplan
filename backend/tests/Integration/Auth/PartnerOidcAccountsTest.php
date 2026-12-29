<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Entity\ExternalIdentity;
use App\Entity\User;
use App\Model\AccountOrigin;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\OidcAccessDenialReason;
use App\Service\Auth\OidcAccessDeniedException;
use App\Service\Auth\OidcPartnerAccounts;
use App\Service\Auth\OidcSessionAccounts;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\SignupPauseSwitch;
use App\Service\Iam\DirectoryGroupSync;
use App\Service\Iam\Partner\PartnerPaidPlan;
use App\Service\Iam\Partner\PartnerSignInDoor;
use App\Service\Iam\UserLifecycleService;
use App\Service\ModelConfigService;
use App\Service\OidcUserService;
use App\Tests\Support\FirstSignInLockFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * A sign-in partner's people, against the database: the partner's issuer
 * and the subject are the account, nothing else reaches it, and the main
 * provider never reaches a partner's account.
 */
final class PartnerOidcAccountsTest extends KernelTestCase
{
    private const MAIN = 'https://login.example.test/realms/synaplan';
    private const ACME = 'https://login.acme.example/realms/main';
    private const BETA = 'https://login.beta.example/realms/main';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testTheSameIssuerAndSubjectSignInToTheSameAccount(): void
    {
        $claims = $this->claims('same');

        $first = $this->accounts()->signIn($this->acme(), $claims);
        $again = $this->accounts()->signIn($this->acme(), $claims);

        self::assertSame($first->getId(), $again->getId());
        self::assertSame($first->getId(), $this->identities()->findOneByTriple('oidc:'.self::ACME, '', $claims['sub'])?->getUserId());
        self::assertSame($first->getId(), $this->sessions()->find($this->acme(), ['sub' => $claims['sub']])?->getId());
    }

    public function testANewPartnerAccountIsMarkedAndKeepsNoMainProviderDetails(): void
    {
        $claims = $this->claims('shape') + ['given_name' => 'Alice', 'family_name' => 'Partner'];

        $id = $this->accounts()->signIn($this->acme(), $claims)->getId();
        $this->em->clear();
        $user = $this->users()->find($id);

        self::assertInstanceOf(User::class, $user);
        self::assertSame($claims['email'], $user->getMail());
        self::assertTrue($user->isEmailVerified());
        self::assertSame('keycloak', $user->getProviderId());
        self::assertTrue($user->isManagedExternally());
        self::assertSame(AccountOrigin::Partner, $user->getOrigin());
        self::assertSame('acme', $user->getOriginRef());
        self::assertSame('acme', $user->getOidcPartner());
        $details = $user->getUserDetails();
        self::assertSame('Alice', $details['first_name'] ?? null);
        self::assertArrayNotHasKey('oidc_sub', $details);
        self::assertArrayNotHasKey('oidc_email', $details);
        self::assertArrayNotHasKey('oidc_username', $details);
    }

    public function testAnotherIssuerWithTheSameSubjectNeverReachesTheAccount(): void
    {
        $claims = $this->claims('shared-sub');
        $acmeAccount = $this->accounts()->signIn($this->acme(), $claims);

        self::assertNull($this->sessions()->find($this->beta(), ['sub' => $claims['sub']]));

        $betaAccount = $this->accounts()->signIn($this->beta(), ['email' => 'beta-'.$claims['email']] + $claims);
        self::assertNotSame($acmeAccount->getId(), $betaAccount->getId());
        self::assertSame('beta', $betaAccount->getOidcPartner());
    }

    public function testAnEmailThatAnotherAccountHasRefusesTheSignInAndCreatesNothing(): void
    {
        $claims = $this->claims('taken');
        $local = self::getContainer()->get(UserLifecycleService::class)->createUser($claims['email']);
        $details = $local->getUserDetails();

        $this->assertRefused(OidcAccessDenialReason::EmailInUse, fn (): User => $this->accounts()->signIn($this->acme(), $claims));

        self::assertNull($this->identities()->findOneByTriple('oidc:'.self::ACME, '', $claims['sub']));
        self::assertCount(1, $this->users()->findBy(['mail' => $claims['email']]));
        $this->em->clear();
        self::assertSame($details, $this->users()->find($local->getId())?->getUserDetails());
    }

    public function testAnEmailThatAnotherPartnerHasRefusesTheSignIn(): void
    {
        $claims = $this->claims('two-partners');
        $this->accounts()->signIn($this->acme(), $claims);

        $this->assertRefused(
            OidcAccessDenialReason::EmailInUse,
            fn (): User => $this->accounts()->signIn($this->beta(), ['sub' => 'beta-'.$claims['sub']] + $claims),
        );
    }

    public function testAPartnersAdministratorRoleNeverMakesAnAdmin(): void
    {
        $user = $this->accounts()->signIn($this->acme(), $this->claims('admin') + [
            'roles' => ['admin', 'administrator'],
            'realm_access' => ['roles' => ['admin', 'administrator']],
            'resource_access' => ['synaplan' => ['roles' => ['admin']]],
        ]);

        self::assertNotSame('ADMIN', $user->getUserLevel());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, bool}>
     */
    public static function addresses(): iterable
    {
        yield 'verified' => [['email_verified' => true], true, true];
        yield 'verified as text' => [['email_verified' => 'true'], true, true];
        yield 'not stated' => [[], true, false];
        yield 'not verified' => [['email_verified' => false], false, false];
        yield 'no email' => [['email' => null], false, false];
        yield 'not an address' => [['email' => 'not-an-address'], false, false];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('addresses')]
    public function testEmailVerifiedDecidesTheAddress(array $override, bool $keepsTheEmail, bool $verified): void
    {
        $claims = $this->claims('address');
        unset($claims['email_verified']);
        $claims = array_filter($override + $claims, static fn (mixed $value): bool => null !== $value);

        $user = $this->accounts()->signIn($this->acme(), $claims);

        $placeholder = sprintf('p-acme-%s@%s', substr(hash('sha256', $claims['sub']), 0, 16), OidcPartnerAccounts::PLACEHOLDER_DOMAIN);
        self::assertSame($keepsTheEmail ? $claims['email'] : $placeholder, $user->getMail());
        self::assertSame($verified, $user->isEmailVerified());
    }

    public function testAReturnSignInThatStatesTheStoredAddressVerifiedConfirmsIt(): void
    {
        $claims = $this->claims('confirm');
        unset($claims['email_verified']);
        $user = $this->accounts()->signIn($this->acme(), $claims);
        self::assertFalse($user->isEmailVerified());

        $this->accounts()->signIn($this->acme(), ['email' => 'other-'.$claims['email'], 'email_verified' => true] + $claims);
        self::assertFalse($this->reloaded($user)->isEmailVerified(), 'Another address confirms nothing.');

        $this->accounts()->signIn($this->acme(), ['email_verified' => 'yes-ish'] + $claims);
        self::assertFalse($this->reloaded($user)->isEmailVerified(), 'Only a plain true confirms.');

        $this->accounts()->signIn($this->acme(), ['email_verified' => true] + $claims);
        self::assertTrue($this->reloaded($user)->isEmailVerified());
        self::assertSame($claims['email'], $this->reloaded($user)->getMail());

        $this->accounts()->signIn($this->acme(), ['email_verified' => false] + $claims);
        self::assertTrue($this->reloaded($user)->isEmailVerified(), 'Nothing takes a verification back.');
    }

    public function testAMainSignInWhoseSubjectAPartnerHoldsUnderAnAccentedIssuerIsRefused(): void
    {
        // The identity key ignores accents: `…/main` and `…/maín` share it.
        $accented = OidcProvider::partner('acme', 'ACME', 'https://login.acme.example/realms/maín', 'synaplan', 'test-partner-acme-secret');
        $claims = $this->claims('accent');
        $partnerAccount = $this->accounts()->signIn($accented, $claims);
        $mainClaims = ['iss' => self::ACME, 'sub' => $claims['sub'], 'email' => 'main-'.$claims['email'], 'email_verified' => true];

        $this->assertRefused(
            OidcAccessDenialReason::SubjectCollision,
            fn () => self::getContainer()->get(OidcUserService::class)->findOrCreateFromClaims($mainClaims),
        );

        $this->em->clear();
        self::assertSame($partnerAccount->getId(), $this->identities()->findOneByTriple('oidc:'.self::ACME, '', $claims['sub'])?->getUserId());
        self::assertSame(0, $this->accountsWithMail($mainClaims['email']));
        self::assertSame($partnerAccount->getId(), $this->accounts()->signIn($accented, $claims)->getId());
    }

    public function testWithoutProvisioningOnlyAnExistingAccountSignsIn(): void
    {
        $existing = $this->accounts()->signIn($this->acme(), $existingClaims = $this->claims('provisioned'));
        $closed = $this->acme(provisioning: false);

        self::assertSame($existing->getId(), $this->accounts()->signIn($closed, $existingClaims)->getId());

        $newcomer = $this->claims('newcomer');
        $this->assertRefused(OidcAccessDenialReason::ProvisioningDisabled, fn (): User => $this->accounts()->signIn($closed, $newcomer));
        self::assertNull($this->identities()->findOneByTriple('oidc:'.self::ACME, '', $newcomer['sub']));
        self::assertNull($this->users()->findOneBy(['mail' => $newcomer['email']]));
    }

    public function testWhileSignUpIsPausedOnlyAnExistingAccountSignsIn(): void
    {
        $existing = $this->accounts()->signIn($this->acme(), $existingClaims = $this->claims('before-pause'));
        $paused = $this->accounts(signupPaused: true);

        self::assertSame($existing->getId(), $paused->signIn($this->acme(), $existingClaims)->getId());

        $newcomer = $this->claims('during-pause');
        $this->assertRefused(OidcAccessDenialReason::SignupPaused, fn (): User => $paused->signIn($this->acme(), $newcomer));
        self::assertNull($this->users()->findOneBy(['mail' => $newcomer['email']]));
    }

    public function testTheMainProviderNeverReachesAPartnerAccount(): void
    {
        $claims = $this->claims('main-reach');
        $this->accounts()->signIn($this->acme(), $claims);
        $main = OidcProvider::main(self::MAIN, 'synaplan-app', '', '', 'openid', 'Enterprise SSO');

        self::assertNull($this->sessions()->find($main, ['sub' => $claims['sub']]));
        self::assertNull($this->sessions()->find($main, ['email' => $claims['email']]));
        self::assertNull($this->sessions()->find($main, ['preferred_username' => $claims['email']]));

        $this->expectException(CustomUserMessageAuthenticationException::class);
        self::getContainer()->get(OidcUserService::class)->findOrCreateFromClaims([
            'iss' => self::MAIN,
            'sub' => 'main-'.$claims['sub'],
            'email' => $claims['email'],
            'email_verified' => true,
        ]);
    }

    public function testASubjectLinkedToAnAccountThePartnerDoesNotManageIsRefused(): void
    {
        // The partner's issuer was once this install's main provider.
        $claims = $this->claims('adopt');
        $before = self::getContainer()->get(OidcUserService::class)->findOrCreateFromClaims(['iss' => self::ACME] + $claims);

        self::assertNull($this->sessions()->find($this->acme(), ['sub' => $claims['sub']]));
        $this->assertRefused(OidcAccessDenialReason::EmailInUse, fn (): User => $this->accounts()->signIn($this->acme(), $claims));

        $this->em->clear();
        self::assertNull($this->users()->find($before->getId())?->getOidcPartner());
    }

    public function testAClosedAccountIsReturnedUntouchedForTheSignInRule(): void
    {
        $claims = $this->claims('closed');
        $user = $this->accounts()->signIn($this->acme(), $claims);
        $user->setAccountStatus(User::ACCOUNT_STATUS_SUSPENDED);
        $this->em->flush();
        $lastLogin = $user->getUserDetails()['oidc_last_login'] ?? null;

        $again = $this->accounts()->signIn($this->acme(), ['given_name' => 'Changed'] + $claims);

        self::assertSame($user->getId(), $again->getId());
        self::assertFalse($again->canSignIn());
        self::assertSame($lastLogin, $again->getUserDetails()['oidc_last_login'] ?? null);
        self::assertArrayNotHasKey('first_name', $again->getUserDetails());
    }

    public function testASubjectThatDiffersOnlyInCaseIsAnotherPerson(): void
    {
        $claims = $this->claims('Case');
        $first = $this->accounts()->signIn($this->acme(), $claims);
        $other = ['sub' => strtolower($claims['sub']), 'email' => 'lower-'.$claims['email'], 'email_verified' => true];
        self::assertNotSame($claims['sub'], $other['sub']);

        $this->assertRefused(OidcAccessDenialReason::SubjectCollision, fn (): User => $this->accounts()->signIn($this->acme(), $other));

        self::assertNull($this->sessions()->find($this->acme(), ['sub' => $other['sub']]), 'The identity key ignores case; the lookup does not.');
        self::assertSame($first->getId(), $this->sessions()->find($this->acme(), ['sub' => $claims['sub']])?->getId());
        self::assertSame(0, $this->accountsWithMail($other['email']));
    }

    public function testALinkThatFailsLeavesNoAccount(): void
    {
        $claims = $this->claims('link-fails');
        $failing = new class(self::getContainer()->get(ManagerRegistry::class)) extends ExternalIdentityRepository {
            public function insertIfAbsent(int $userId, string $source, string $externalId, string $instanceId = '', ?int $apiKeyId = null, ?string $mode = null): ?ExternalIdentity
            {
                throw new \RuntimeException('The identity could not be written.');
            }
        };

        try {
            $this->accounts(identities: $failing)->signIn($this->acme(), $claims);
            self::fail('The sign-in did not fail.');
        } catch (\RuntimeException $e) {
            self::assertSame('The identity could not be written.', $e->getMessage());
        }

        self::assertSame(0, $this->accountsWithMail($claims['email']), 'Without its link the account would block every retry with its email.');
        $this->em->clear();
        self::assertNotNull($this->accounts()->signIn($this->acme(), $claims)->getId(), 'A retry makes the account.');
    }

    public function testTheSecondOfTwoFirstSignInsJoinsTheFirstAccount(): void
    {
        $claims = $this->claims('race');
        $winner = $this->accounts()->signIn($this->acme(), $claims);

        // The second sign-in, with the very same claims, looked before the
        // first one linked the identity; under the lock it reads it again.
        $joined = $this->accounts(identities: $this->lateIdentities(misses: 1))->signIn($this->acme(), $claims);

        self::assertSame($winner->getId(), $joined->getId());
        self::assertSame(1, $this->accountsWithMail($claims['email']));
    }

    public function testWithoutTheLockTheIdentitysUniqueKeyStillDecides(): void
    {
        $claims = $this->claims('race-unlocked');
        $winner = $this->accounts()->signIn($this->acme(), $claims);
        // Missed outside and inside the lock (as when the lock times out);
        // another email so the account itself can be written.
        $second = ['email' => 'second-'.$claims['email']] + $claims;

        $joined = $this->accounts(identities: $this->lateIdentities(misses: 2))->signIn($this->acme(), $second);

        self::assertSame($winner->getId(), $joined->getId());
        self::assertSame(0, $this->accountsWithMail($second['email']), 'The losing account is rolled back.');
        self::assertSame($winner->getId(), $this->identities()->findOneByTriple('oidc:'.self::ACME, '', $claims['sub'])?->getUserId());
    }

    /** An identity repository whose first lookups miss, as a sign-in that ran before another one committed. */
    private function lateIdentities(int $misses): ExternalIdentityRepository
    {
        return new class(self::getContainer()->get(ManagerRegistry::class), $misses) extends ExternalIdentityRepository {
            public function __construct(ManagerRegistry $registry, private int $misses)
            {
                parent::__construct($registry);
            }

            public function findOneByTriple(string $source, string $instanceId, string $externalId): ?ExternalIdentity
            {
                if ($this->misses > 0) {
                    --$this->misses;

                    return null;
                }

                return parent::findOneByTriple($source, $instanceId, $externalId);
            }
        };
    }

    public function testASubjectLongerThanAnIdentityCanHoldIsRefusedBeforeAnAccountIsMade(): void
    {
        $claims = ['sub' => str_repeat('s', 200)] + $this->claims('long-sub');

        $this->assertRefused(OidcAccessDenialReason::SubjectCollision, fn (): User => $this->accounts()->signIn($this->acme(), $claims));

        self::assertSame(0, $this->accountsWithMail($claims['email']));
    }

    public function testAnEmailLongerThanTheMailColumnTakesThePlaceholder(): void
    {
        $long = str_repeat('a', 60).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.example';
        $claims = ['email' => $long] + $this->claims('long');

        $user = $this->accounts()->signIn($this->acme(), $claims);

        self::assertStringEndsWith('@'.OidcPartnerAccounts::PLACEHOLDER_DOMAIN, $user->getMail());
        self::assertFalse($user->isEmailVerified());
    }

    private function reloaded(User $user): User
    {
        $this->em->clear();
        $fresh = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);

        return $fresh;
    }

    private function accountsWithMail(string $mail): int
    {
        $query = $this->em->getConnection()->prepare('SELECT COUNT(*) FROM BUSER WHERE BMAIL = :mail');
        $query->bindValue('mail', $mail);

        return (int) $query->executeQuery()->fetchOne();
    }

    private function accounts(bool $signupPaused = false, ?ExternalIdentityRepository $identities = null): OidcPartnerAccounts
    {
        $container = self::getContainer();
        $pause = $this->createStub(SignupPauseSwitch::class);
        $pause->method('isPaused')->willReturn($signupPaused);

        return new OidcPartnerAccounts(
            $this->users(),
            $this->em,
            $identities ?? $this->identities(),
            $container->get(ModelConfigService::class),
            $container->get(DirectoryGroupSync::class),
            $pause,
            new NullLogger(),
            $container->get(PartnerSignInDoor::class),
            $container->get(PartnerPaidPlan::class),
            FirstSignInLockFixture::inMemory(),
        );
    }

    private function sessions(): OidcSessionAccounts
    {
        return new OidcSessionAccounts($this->users(), $this->em->getConnection(), $this->identities(), new NullLogger());
    }

    private function acme(bool $provisioning = true): OidcProvider
    {
        return OidcProvider::partner('acme', 'ACME', self::ACME, 'synaplan', 'test-partner-acme-secret', provisioning: $provisioning);
    }

    private function beta(): OidcProvider
    {
        return OidcProvider::partner('beta', 'Beta', self::BETA, 'synaplan', 'test-partner-beta-secret');
    }

    /**
     * @return array{sub: string, email: string, email_verified: bool}
     */
    private function claims(string $label): array
    {
        $unique = $label.'-'.bin2hex(random_bytes(5));

        return ['sub' => 'sub-'.$unique, 'email' => $unique.'@partner.example.test', 'email_verified' => true];
    }

    private function assertRefused(OidcAccessDenialReason $reason, \Closure $signIn): void
    {
        try {
            $signIn();
            self::fail('The sign-in was not refused.');
        } catch (OidcAccessDeniedException $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }

    private function identities(): ExternalIdentityRepository
    {
        return self::getContainer()->get(ExternalIdentityRepository::class);
    }
}
