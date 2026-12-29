<?php

declare(strict_types=1);

namespace App\Tests\Integration\Iam;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Entity\User;
use App\Repository\AuditLogEntryRepository;
use App\Repository\PartnerCustomerRepository;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Service\Auth\OidcAccessDenialReason;
use App\Service\Auth\OidcAccessDeniedException;
use App\Service\Auth\OidcClaimResolver;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\Erasure\PartnerEraser;
use App\Service\Iam\Erasure\UserErasure;
use App\Service\Iam\Partner\PartnerCustomers;
use App\Service\Iam\Partner\PartnerRefusal;
use App\Service\Iam\Partner\PartnerRefusedException;
use App\Service\Iam\Partner\PartnerRegistry;
use App\Service\Iam\Partner\PartnerSignInDoor;
use App\Tests\Support\PartnerRegistryFixture;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The partner registry against the database: which partner an account
 * belongs to, who decides it, and what the environment writes.
 */
final class PartnerRegistryTest extends KernelTestCase
{
    private const ACME = 'https://login.acme.example/realms/main';
    private const BETA = 'https://login.beta.example/realms/main';
    private const MANAGER_ROLE = 'synaplan-partner-admin';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAnAccountHasOnePartnerAndTheFirstDoorWins(): void
    {
        $fixture = $this->fixture();
        $first = $this->partners()->findOrCreate($this->slug('first'), 'First');
        $second = $this->partners()->findOrCreate($this->slug('second'), 'Second');
        $user = $fixture->account($this->mail('one'));

        self::assertTrue($fixture->customers->link($user, $first, PartnerCustomer::VIA_AFFILIATE));
        self::assertFalse($fixture->customers->link($user, $second, PartnerCustomer::VIA_IMPORT));
        self::assertFalse($fixture->customers->link($user, $first, PartnerCustomer::VIA_ADMIN));

        $link = $this->linkOf($fixture, $user);
        self::assertSame($first->getId(), $link['partnerId']);
        self::assertSame(PartnerCustomer::VIA_AFFILIATE, $link['via']);
        self::assertFalse($this->links()->insertIfAbsent((int) $user->getId(), (int) $second->getId(), PartnerCustomer::VIA_ADMIN), 'The account is the key: a second link cannot be written.');
    }

    public function testASignInThroughAPartnerLinksTheAccountOnce(): void
    {
        $fixture = $this->fixture([], $this->acme());
        $claims = $this->claims('door');

        $user = $fixture->accounts()->signIn($this->acme(), $claims);
        $again = $fixture->accounts()->signIn($this->acme(), $claims);

        $partner = $this->partners()->findBySlug('acme');
        self::assertInstanceOf(Partner::class, $partner);
        self::assertSame('ACME', $partner->getName(), 'A sign-in partner that PARTNERS does not name takes the name of its sign-in.');
        self::assertNull($partner->getDistributorId());
        self::assertSame($user->getId(), $again->getId());
        $link = $this->linkOf($fixture, $user);
        self::assertSame($partner->getId(), $link['partnerId']);
        self::assertSame(PartnerCustomer::VIA_OIDC, $link['via']);
        self::assertSame(PartnerCustomer::ROLE_CUSTOMER, $link['role']);
    }

    public function testAnAccountFromBeforeTheRegistryIsLinkedAtItsNextSignInOrAtOnce(): void
    {
        $fixture = $this->fixture([], $this->acme());
        $returning = $this->claims('returning');
        $silent = $this->claims('silent');
        $first = $fixture->accounts()->signIn($this->acme(), $returning);
        $second = $fixture->accounts()->signIn($this->acme(), $silent);
        $this->links()->delete((int) $first->getId());
        $this->links()->delete((int) $second->getId());

        $fixture->accounts()->signIn($this->acme(), $returning);
        self::assertSame(PartnerCustomer::VIA_OIDC, $this->linkOf($fixture, $first)['via']);
        self::assertNull($fixture->customers->of((int) $second->getId()));

        self::assertSame(['acme' => 1], $fixture->registry->linkSignInAccounts());
        self::assertSame(PartnerCustomer::VIA_OIDC, $this->linkOf($fixture, $second)['via']);
        self::assertSame([], $fixture->registry->linkSignInAccounts(), 'A second run changes nothing.');
    }

    public function testAnAccountOfAPartnerSignInStaysWithThatPartner(): void
    {
        $fixture = $this->fixture([], $this->acme());
        $user = $fixture->accounts()->signIn($this->acme(), $this->claims('stays'));
        $other = $this->partners()->findOrCreate($this->slug('other'), 'Other');

        $this->assertRefused(PartnerRefusal::SetBySignIn, fn () => $fixture->customers->assign($user, $other, 1));
        $this->assertRefused(PartnerRefusal::SetBySignIn, fn (): bool => $fixture->customers->unlink($user, 1));
        $this->assertRefused(PartnerRefusal::SetBySignIn, fn (): bool => $fixture->customers->link($user, $other, PartnerCustomer::VIA_AFFILIATE));

        // Also while its link is missing: the account says whose it is.
        $this->links()->delete((int) $user->getId());
        $this->assertRefused(PartnerRefusal::SetBySignIn, fn () => $fixture->customers->assign($user, $other, 1));
        $own = $this->partners()->findBySlug('acme');
        self::assertInstanceOf(Partner::class, $own);
        $fixture->customers->assign($user, $own, 1);
        self::assertSame(PartnerCustomer::VIA_OIDC, $this->linkOf($fixture, $user)['via'], 'Whichever door links it, the link of a sign-in account is the sign-in\'s.');
    }

    public function testAnAdministratorMovesAndUnlinksAnAccountWithAPasswordOfItsOwn(): void
    {
        $fixture = $this->fixture();
        $from = $this->partners()->findOrCreate($this->slug('from'), 'From');
        $to = $this->partners()->findOrCreate($this->slug('to'), 'To');
        $user = $fixture->account($this->mail('moved'));

        $fixture->customers->assign($user, $from, 1);
        $fixture->customers->setManager((int) $user->getId(), $from, true, PartnerCustomer::ROLE_VIA_ADMIN, 1);
        $fixture->customers->assign($user, $to, 1);

        $link = $this->linkOf($fixture, $user);
        self::assertSame($to->getId(), $link['partnerId']);
        self::assertSame(PartnerCustomer::VIA_ADMIN, $link['via']);
        self::assertSame(PartnerCustomer::ROLE_CUSTOMER, $link['role'], 'A manager of the old partner arrives as a customer of the new one.');

        $fixture->customers->unlink($user, 1);
        self::assertNull($fixture->customers->of((int) $user->getId()));
    }

    public function testAMoveOrAnUnlinkTouchesOnlyTheLinkThatWasRead(): void
    {
        $fixture = $this->fixture();
        $first = $this->partners()->findOrCreate($this->slug('first'), 'First');
        $second = $this->partners()->findOrCreate($this->slug('second'), 'Second');
        $third = $this->partners()->findOrCreate($this->slug('third'), 'Third');
        $user = $fixture->account($this->mail('moved'));
        $userId = (int) $user->getId();
        $fixture->customers->assign($user, $first, 1);
        $read = $this->linkOf($fixture, $user);

        // Another request moves the account before this one writes.
        $fixture->customers->assign($user, $second, 1);
        $unlinks = $this->audited('partner.unlink');

        self::assertFalse($this->links()->move($userId, $read, (int) $third->getId()));
        self::assertFalse($this->links()->deleteOf($userId, $read));
        self::assertFalse($fixture->customers->unlink($user, 1, '', $first), 'The account is not the first partner\'s any more.');
        self::assertSame((int) $second->getId(), $this->linkOf($fixture, $user)['partnerId'], 'The link the other request wrote stands.');
        self::assertSame($unlinks, $this->audited('partner.unlink'), 'Nothing was removed, so nothing is told.');

        self::assertTrue($fixture->customers->unlink($user, 1, '', $second));
        self::assertNull($fixture->customers->of($userId));
        self::assertSame($unlinks + 1, $this->audited('partner.unlink'));
        self::assertFalse($fixture->customers->unlink($user, 1), 'An account without a partner is taken out of none.');
        self::assertSame($unlinks + 1, $this->audited('partner.unlink'));
    }

    public function testAPausedPartnerTakesNoNewCustomerAndKeepsItsOwn(): void
    {
        $open = $this->fixture([], $this->acme());
        $known = $this->claims('known');
        $user = $open->accounts()->signIn($this->acme(), $known);

        $paused = $this->fixture([['slug' => 'acme', 'name' => 'ACME', 'status' => 'paused']], $this->acme());
        try {
            $paused->accounts()->signIn($this->acme(), $this->claims('new'));
            self::fail('A paused partner made an account.');
        } catch (OidcAccessDeniedException $e) {
            self::assertSame(OidcAccessDenialReason::ProvisioningDisabled, $e->reason);
        }
        self::assertSame($user->getId(), $paused->accounts()->signIn($this->acme(), $known)->getId(), 'Its customers keep signing in.');

        $partner = $this->partners()->findBySlug('acme');
        self::assertInstanceOf(Partner::class, $partner);
        self::assertTrue($partner->isPaused());
        $local = $paused->account($this->mail('late'));
        $this->assertRefused(PartnerRefusal::Paused, fn (): bool => $paused->customers->link($local, $partner, PartnerCustomer::VIA_AFFILIATE));
        $this->assertRefused(PartnerRefusal::Paused, fn () => $paused->customers->assign($local, $partner, 1));
    }

    public function testTheVariableWinsOverAStoredRow(): void
    {
        $slug = $this->slug('env');
        $distributor = $this->fixture()->account($this->mail('distributor'));
        $stored = $this->partners()->findOrCreate($slug, 'Typed by hand');
        $stored->setStatus(Partner::STATUS_PAUSED);
        $this->partners()->save($stored);

        $fixture = $this->fixture([
            ['slug' => $slug, 'name' => 'From the variable', 'distributor' => strtoupper((string) $distributor->getMail()), 'affiliateRef' => 'dub_'.$slug],
            ['slug' => 'Not A Slug', 'name' => 'Broken'],
            ['slug' => $this->slug('second'), 'name' => 'Second'],
        ]);
        $fixture->registry->sync();
        $this->em->clear();

        $partner = $this->partners()->findBySlug($slug);
        self::assertInstanceOf(Partner::class, $partner);
        self::assertSame('From the variable', $partner->getName());
        self::assertSame(Partner::STATUS_ACTIVE, $partner->getStatus());
        self::assertSame($distributor->getId(), $partner->getDistributorId());
        self::assertSame('dub_'.$slug, $partner->getAffiliateRef());
        self::assertTrue($fixture->registry->isLocked($partner));
        self::assertSame($partner->getId(), $fixture->registry->byAffiliateRef('dub_'.$slug)?->getId());
        self::assertCount(2, array_filter(
            $this->partners()->ordered(),
            static fn (Partner $row): bool => in_array($row->getName(), ['From the variable', 'Second'], true),
        ), 'A broken entry is refused alone.');

        // A slug the variable no longer names keeps its row and is no longer locked.
        $later = $this->fixture();
        $later->registry->sync();
        $kept = $this->partners()->findBySlug($slug);
        self::assertInstanceOf(Partner::class, $kept);
        self::assertFalse($later->registry->isLocked($kept));
        self::assertSame($distributor->getId(), $kept->getDistributorId());
    }

    public function testABrokenVariableNeverBreaksASignIn(): void
    {
        $fixture = $this->fixture('{"not": "a list"', $this->acme());

        $user = $fixture->accounts()->signIn($this->acme(), $this->claims('broken'));

        self::assertSame(PartnerCustomer::VIA_OIDC, $this->linkOf($fixture, $user)['via']);
    }

    public function testAnAddressOfTheVariableNamesOnlyAnAccountItCanTrust(): void
    {
        $slug = $this->slug('trust');
        $accounts = $this->fixture([], $this->acme(), $this->beta());
        $unverified = $accounts->account($this->mail('unverified'), verified: false);
        $accented = $accounts->account('jos'."\u{e9}".'-'.bin2hex(random_bytes(4)).'@example.test');
        $foreign = $accounts->accounts()->signIn($this->beta(), $this->claims('foreign'));

        foreach ([$unverified->getMail(), str_replace("\u{e9}", 'e', (string) $accented->getMail()), $foreign->getMail()] as $address) {
            $fixture = $this->fixture([['slug' => $slug, 'name' => 'Trust', 'distributor' => $address, 'managers' => [$address]]], $this->acme(), $this->beta());
            $fixture->registry->sync();
            $this->em->clear();

            $partner = $this->partners()->findBySlug($slug);
            self::assertInstanceOf(Partner::class, $partner);
            self::assertNull($partner->getDistributorId(), 'An address that proves nothing here names no distributor.');
            self::assertSame([], $this->links()->managerIds((int) $partner->getId(), PartnerCustomer::ROLE_VIA_ENVIRONMENT));
        }
        self::assertSame('beta', $this->partners()->find($this->linkOf($accounts, $foreign)['partnerId'])?->getSlug());
    }

    public function testTheVariableNamesAPartnersManagersAndTakesTheRoleBack(): void
    {
        $slug = $this->slug('managed');
        $accounts = $this->fixture();
        $kept = $accounts->account($this->mail('kept'));
        $dropped = $accounts->account($this->mail('dropped'));
        $elsewhere = $accounts->account($this->mail('elsewhere'));
        $accounts->customers->link($elsewhere, $this->partners()->findOrCreate($this->slug('elsewhere'), 'Elsewhere'), PartnerCustomer::VIA_AFFILIATE);

        $fixture = $this->fixture([['slug' => $slug, 'name' => 'Managed', 'managers' => [$kept->getMail(), $dropped->getMail(), $elsewhere->getMail()]]]);
        $fixture->registry->sync();
        $partner = $this->partners()->findBySlug($slug);
        self::assertInstanceOf(Partner::class, $partner);

        $link = $this->linkOf($fixture, $kept);
        self::assertSame($partner->getId(), $link['partnerId']);
        self::assertSame(PartnerCustomer::VIA_ADMIN, $link['via']);
        self::assertSame(PartnerCustomer::ROLE_MANAGER, $link['role']);
        self::assertSame(PartnerCustomer::ROLE_VIA_ENVIRONMENT, $link['roleVia']);
        self::assertNotSame($partner->getId(), $this->linkOf($fixture, $elsewhere)['partnerId'], 'A customer of another partner is left alone.');
        self::assertEqualsCanonicalizing(
            [(int) $kept->getId(), (int) $dropped->getId()],
            $this->links()->managerIds((int) $partner->getId(), PartnerCustomer::ROLE_VIA_ENVIRONMENT),
        );

        $this->fixture([['slug' => $slug, 'name' => 'Managed', 'managers' => [$kept->getMail()]]])->registry->sync();

        self::assertSame([(int) $kept->getId()], $this->links()->managerIds((int) $partner->getId(), PartnerCustomer::ROLE_VIA_ENVIRONMENT));
        self::assertSame(PartnerCustomer::ROLE_CUSTOMER, $this->linkOf($fixture, $dropped)['role'], 'The person stays a customer.');
    }

    public function testARoleAtThePartnerMakesAManagerForAsLongAsTheTokenCarriesIt(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);
        $claims = $this->claims('boss');
        $withRole = $claims + ['realm_access' => ['roles' => ['offline_access', self::MANAGER_ROLE]]];
        $clientRole = $claims + ['resource_access' => ['synaplan' => ['roles' => [self::MANAGER_ROLE]]]];
        $nearMiss = $claims + ['realm_access' => ['roles' => [strtoupper(self::MANAGER_ROLE), self::MANAGER_ROLE.'-2']], 'roles' => ['administrator']];

        $user = $fixture->accounts()->signIn($signIn, $withRole);
        $userId = (int) $user->getId();
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_CLAIM], $this->role($fixture, $userId));
        self::assertFalse($user->isAdmin(), 'A role at the partner never makes an administrator.');

        $fixture->door->refreshed($signIn, $user, $nearMiss);
        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($fixture, $userId), 'A token without the exact role ends it at the next refresh.');

        $fixture->door->refreshed($signIn, $user, $clientRole);
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_CLAIM], $this->role($fixture, $userId));

        // A sign-in that names no manager role any more ends every role it gave.
        $plain = $this->fixture([], $this->acme());
        $plain->accounts()->signIn($this->acme(), $this->claims('someone-else'));
        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($plain, $userId));
    }

    public function testARoleOfAClaimEndsWhenTheSignInNamesNoRoleAnyMore(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $named = $this->fixture([['slug' => 'acme', 'name' => 'ACME']], $signIn);
        $claims = $this->claims('boss') + ['realm_access' => ['roles' => [self::MANAGER_ROLE]]];
        $second = $this->claims('deputy') + ['realm_access' => ['roles' => [self::MANAGER_ROLE]]];
        $user = $named->accounts()->signIn($signIn, $claims);
        $deputy = $named->accounts()->signIn($signIn, $second);
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_CLAIM], $this->role($named, (int) $user->getId()));

        // The next token ends it, also for a partner the variable names.
        $plain = $this->fixture([['slug' => 'acme', 'name' => 'ACME']], $this->acme());
        $plain->door->refreshed($this->acme(), $user, $claims);
        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($plain, (int) $user->getId()));

        // And a sync ends it for the people who have not come back yet.
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_CLAIM], $this->role($plain, (int) $deputy->getId()));
        $plain->registry->sync();
        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($plain, (int) $deputy->getId()));
    }

    public function testARoleOfAClaimEndsWhenThePartnerHasNoSignInAnyMore(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);
        $user = $fixture->accounts()->signIn($signIn, $this->claims('boss') + ['realm_access' => ['roles' => [self::MANAGER_ROLE]]]);
        $partner = $this->partners()->findBySlug('acme');
        self::assertInstanceOf(Partner::class, $partner);
        $byHand = $fixture->account($this->mail('by-hand'));
        $fixture->customers->assign($byHand, $partner, 1);
        $fixture->customers->setManager((int) $byHand->getId(), $partner, true, PartnerCustomer::ROLE_VIA_ADMIN, 1);

        $gone = $this->fixture();
        $gone->registry->sync();

        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($gone, (int) $user->getId()));
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ADMIN], $this->role($gone, (int) $byHand->getId()), 'A role an administrator gave is not a claim\'s to take back.');
    }

    public function testTheManagersOfAnEntryEndWhenTheEntryLeavesTheVariable(): void
    {
        $slug = $this->slug('left');
        $accounts = $this->fixture();
        $named = $accounts->account($this->mail('named'));
        $byHand = $accounts->account($this->mail('by-hand'));
        $this->fixture([['slug' => $slug, 'name' => 'Left', 'managers' => [$named->getMail()]]])->registry->sync();
        $partner = $this->partners()->findBySlug($slug);
        self::assertInstanceOf(Partner::class, $partner);
        $accounts->customers->assign($byHand, $partner, 1);
        $accounts->customers->setManager((int) $byHand->getId(), $partner, true, PartnerCustomer::ROLE_VIA_ADMIN, 1);
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ENVIRONMENT], $this->role($accounts, (int) $named->getId()));

        $gone = $this->fixture();
        $gone->registry->sync();

        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($gone, (int) $named->getId()), 'Nobody names the manager any more; the account stays a customer.');
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ADMIN], $this->role($gone, (int) $byHand->getId()), 'A role an administrator gave is not the variable\'s to take back.');
        self::assertInstanceOf(Partner::class, $this->partners()->findBySlug($slug), 'The row stays.');
    }

    public function testASignInTakesBackTheRolesOfAnEntryThatLeftTheVariable(): void
    {
        $signIn = $this->acme();
        $accounts = $this->fixture();
        $named = $accounts->account($this->mail('named'));
        $this->fixture([['slug' => 'acme', 'name' => 'ACME', 'managers' => [$named->getMail()]]], $signIn)->registry->sync();
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ENVIRONMENT], $this->role($accounts, (int) $named->getId()));

        $left = $this->fixture([], $signIn);
        $left->accounts()->signIn($signIn, $this->claims('someone'));

        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($left, (int) $named->getId()));
    }

    public function testAClientWithDotsInItsNameKeepsItsRoles(): void
    {
        $signIn = OidcProvider::partner('acme', 'ACME', self::ACME, 'synaplan.app', 'test-partner-acme-secret', managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);

        $boss = $fixture->accounts()->signIn($signIn, $this->claims('boss') + ['resource_access' => ['synaplan.app' => ['roles' => [self::MANAGER_ROLE]]]]);
        $nested = $fixture->accounts()->signIn($signIn, $this->claims('nested') + ['resource_access' => ['synaplan' => ['app' => ['roles' => [self::MANAGER_ROLE]]]]]);

        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_CLAIM], $this->role($fixture, (int) $boss->getId()), 'The client ID is one key of resource_access.');
        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($fixture, (int) $nested->getId()), 'Nested keys are another client.');
    }

    public function testALinkIsNotWrittenWithoutItsAuditRow(): void
    {
        $fixture = $this->fixture();
        $partner = $this->partners()->findOrCreate($this->slug('atomic'), 'Atomic');
        $user = $fixture->account($this->mail('late'));
        $customers = $this->customersWithoutAnAuditLog();

        try {
            $customers->link($user, $partner, PartnerCustomer::VIA_ADMIN, 1);
            self::fail('The audit row was not written, and nothing said so.');
        } catch (\RuntimeException $e) {
            self::assertSame('The audit log is away.', $e->getMessage());
        }

        self::assertNull($fixture->customers->of((int) $user->getId()), 'A link without its audit row is rolled back.');
        self::assertTrue($fixture->customers->link($user, $partner, PartnerCustomer::VIA_ADMIN, 1), 'The next try writes both.');
        $fixture->customers->setManager((int) $user->getId(), $partner, true, PartnerCustomer::ROLE_VIA_ADMIN, 1);
        self::assertFalse($this->changesWithoutAnAuditLog(static fn (): bool => $customers->setManager((int) $user->getId(), $partner, false, PartnerCustomer::ROLE_VIA_ADMIN, 1)));
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ADMIN], $this->role($fixture, (int) $user->getId()), 'The role is as it was.');
        self::assertFalse($this->changesWithoutAnAuditLog(static fn (): bool => $customers->unlink($user, 1)));
        self::assertNotNull($fixture->customers->of((int) $user->getId()), 'The link is as it was.');
    }

    public function testARegistryThatCannotBeWrittenLeavesTheSignInItsEntityManager(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);
        $claims = $this->claims('signs-in') + ['realm_access' => ['roles' => [self::MANAGER_ROLE]]];
        $user = $fixture->accounts()->signIn($signIn, $claims);
        $this->links()->delete((int) $user->getId());
        $door = new PartnerSignInDoor($fixture->registry, $this->customersWithoutAnAuditLog(), new OidcClaimResolver(), new NullLogger());

        $door->entered($signIn, $user, $claims);

        self::assertNull($fixture->customers->of((int) $user->getId()), 'Nothing of the registry was written.');
        self::assertTrue($this->em->isOpen(), 'The sign-in goes on with the entity manager it had.');
        $user->setUserDetails($user->getUserDetails() + ['locale' => 'de']);
        $this->em->flush();
        $fixture->door->entered($signIn, $user, $claims);
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_CLAIM], $this->role($fixture, (int) $user->getId()), 'The next sign-in writes what this one could not.');
    }

    public function testARoleTheTokenNoLongerCarriesEndsEvenWithoutItsAuditRow(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);
        $claims = $this->claims('boss');
        $user = $fixture->accounts()->signIn($signIn, $claims + ['realm_access' => ['roles' => [self::MANAGER_ROLE]]]);
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_CLAIM], $this->role($fixture, (int) $user->getId()));
        $door = new PartnerSignInDoor($fixture->registry, $this->customersWithoutAnAuditLog(), new OidcClaimResolver(), new NullLogger());

        // The partner took the role away, and the audit log is away.
        $door->refreshed($signIn, $user, $claims);

        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($fixture, (int) $user->getId()), 'Nobody keeps a role the partner took away.');
    }

    public function testNoSessionStartsOrGoesOnWithARoleThatCouldNotBeEnded(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);
        $claims = $this->claims('boss');
        $asManager = $claims + ['realm_access' => ['roles' => [self::MANAGER_ROLE]]];
        $user = $fixture->accounts()->signIn($signIn, $asManager);
        // The registry is read, and none of its rows can be written.
        $links = $this->createStub(PartnerCustomerRepository::class);
        $links->method('of')->willReturnCallback(fn (int $userId): ?array => $this->links()->of($userId));
        $links->method('atomically')->willReturnCallback(static fn (\Closure $change): mixed => $change());
        $links->method('setRole')->willThrowException(new \RuntimeException('The database takes no write.'));
        $door = new PartnerSignInDoor($fixture->registry, new PartnerCustomers($links, self::getContainer()->get(AuditLogWriter::class)), new OidcClaimResolver(), new NullLogger());

        self::assertTrue($door->refreshed($signIn, $user, $asManager), 'A token that carries the role changes nothing.');
        self::assertFalse($door->refreshed($signIn, $user, $claims), 'The partner took the role away and its end was not written.');
        self::assertFalse($door->entered($signIn, $user, $claims));
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_CLAIM], $this->role($fixture, (int) $user->getId()));
        try {
            $fixture->accounts(door: $door)->signIn($signIn, $claims);
            self::fail('A sign-in started a session with a role the partner took away.');
        } catch (OidcAccessDeniedException $e) {
            self::assertSame(OidcAccessDenialReason::ManagerRoleNotEnded, $e->reason);
        }

        // With the registry back, the next sign-in ends the role and goes on.
        self::assertSame((int) $user->getId(), (int) $fixture->accounts()->signIn($signIn, $claims)->getId());
        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($fixture, (int) $user->getId()));
    }

    public function testAFailureBeforeTheRoleIsReadStillEndsARoleTheTokenLacks(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);
        $claims = $this->claims('boss');
        $user = $fixture->accounts()->signIn($signIn, $claims + ['realm_access' => ['roles' => [self::MANAGER_ROLE]]]);
        // Another part of the registry fails at this sign-in; the link itself can be written.
        $registry = $this->createStub(PartnerRegistry::class);
        $registry->method('forSignIn')->willThrowException(new \RuntimeException('The partner cannot be read.'));
        $door = new PartnerSignInDoor($registry, $fixture->customers, new OidcClaimResolver(), new NullLogger());

        self::assertTrue($door->entered($signIn, $user, $claims), 'The sign-in goes on: the role could be ended.');
        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($fixture, (int) $user->getId()));
    }

    public function testARegistryThatCannotBeReadEndsNoSession(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);
        $claims = $this->claims('plain');
        $user = $fixture->accounts()->signIn($signIn, $claims);
        $links = $this->createStub(PartnerCustomerRepository::class);
        $links->method('of')->willThrowException(new \RuntimeException('The database is away.'));
        $door = new PartnerSignInDoor($fixture->registry, new PartnerCustomers($links, self::getContainer()->get(AuditLogWriter::class)), new OidcClaimResolver(), new NullLogger());

        self::assertTrue($door->refreshed($signIn, $user, $claims), 'No role is answered from a registry that cannot be read, so nothing is at stake.');
        self::assertTrue($door->entered($signIn, $user, $claims));
    }

    public function testAPartnerPausedWhileAFirstSignInRunsMakesNoAccount(): void
    {
        $signIn = $this->acme();
        $fixture = $this->fixture([], $signIn);
        $partner = $fixture->registry->forSignIn($signIn);
        self::assertTrue($fixture->door->admitsNewAccount($signIn));

        // Another request pauses the partner; this one still holds the object it loaded.
        $this->em->getConnection()->executeStatement('UPDATE BPARTNERS SET BSTATUS = :status WHERE BID = :id', ['status' => Partner::STATUS_PAUSED, 'id' => $partner->getId()]);
        self::assertFalse($partner->isPaused());
        self::assertFalse($fixture->door->admitsNewAccount($signIn), 'The row decides, not the object.');

        // The pause lands between the first look and the account's transaction.
        $door = $this->createMock(PartnerSignInDoor::class);
        $door->expects(self::exactly(2))->method('admitsNewAccount')->willReturnOnConsecutiveCalls(true, false);
        $claims = $this->claims('late');
        try {
            $fixture->accounts(door: $door)->signIn($signIn, $claims);
            self::fail('A paused partner made an account.');
        } catch (OidcAccessDeniedException $e) {
            self::assertSame(OidcAccessDenialReason::ProvisioningDisabled, $e->reason);
        }
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['mail' => $claims['email']]));
        self::assertTrue($this->em->isOpen());
    }

    public function testPausingAPartnerKeepsTheManagersTheVariableNames(): void
    {
        $slug = $this->slug('paused');
        $accounts = $this->fixture();
        $manager = $accounts->account($this->mail('manager'));
        $late = $accounts->account($this->mail('late'));
        $this->fixture([['slug' => $slug, 'name' => 'Paused', 'managers' => [$manager->getMail()]]])->registry->sync();
        $partner = $this->partners()->findBySlug($slug);
        self::assertInstanceOf(Partner::class, $partner);

        $paused = $this->fixture([['slug' => $slug, 'name' => 'Paused', 'status' => 'paused', 'managers' => [$manager->getMail(), $late->getMail()]]]);
        $paused->registry->sync();
        $paused->registry->sync();

        self::assertTrue($partner->isPaused());
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ENVIRONMENT], $this->role($paused, (int) $manager->getId()), 'A manager from before the pause keeps the role.');
        self::assertNull($paused->customers->of((int) $late->getId()), 'A paused partner takes no new customer, also as a manager.');
        self::assertFalse($paused->customers->link($manager, $partner, PartnerCustomer::VIA_AFFILIATE), 'An account that has a partner is not a new customer: nothing to link, nothing to refuse.');
    }

    public function testARoleAnotherSourceGaveMeanwhileIsNotOverwritten(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);
        $user = $fixture->accounts()->signIn($signIn, $this->claims('raced') + ['realm_access' => ['roles' => [self::MANAGER_ROLE]]]);
        $userId = (int) $user->getId();
        $partner = $this->partners()->findBySlug('acme');
        self::assertInstanceOf(Partner::class, $partner);
        // A refresh read the link while the claim held the role ...
        $read = $this->linkOf($fixture, $user);
        // ... and before it wrote, an administrator gave the role.
        self::assertTrue($fixture->customers->setManager($userId, $partner, true, PartnerCustomer::ROLE_VIA_ADMIN, 1));

        self::assertFalse($this->links()->setRole($userId, $read, PartnerCustomer::ROLE_CUSTOMER, null), 'The link is no longer what was read.');
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ADMIN], $this->role($fixture, $userId));

        $other = $this->partners()->findOrCreate($this->slug('moved'), 'Moved');
        $local = $fixture->account($this->mail('moved'));
        $fixture->customers->assign($local, $partner, 1);
        $stale = $this->linkOf($fixture, $local);
        $fixture->customers->assign($local, $other, 1);
        self::assertFalse($this->links()->setRole((int) $local->getId(), $stale, PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ADMIN), 'A role is never written onto a link that moved to another partner.');
        self::assertSame([PartnerCustomer::ROLE_CUSTOMER, null], $this->role($fixture, (int) $local->getId()));
    }

    public function testTheVariableNeverTakesOverARoleAnAdministratorGave(): void
    {
        $slug = $this->slug('both');
        $accounts = $this->fixture();
        $manager = $accounts->account($this->mail('manager'));
        $partner = $this->partners()->findOrCreate($slug, 'Both');
        $accounts->customers->assign($manager, $partner, 1);
        $accounts->customers->setManager((int) $manager->getId(), $partner, true, PartnerCustomer::ROLE_VIA_ADMIN, 1);

        // The variable names the same person, and later drops the name.
        $this->fixture([['slug' => $slug, 'name' => 'Both', 'managers' => [$manager->getMail()]]])->registry->sync();
        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ADMIN], $this->role($accounts, (int) $manager->getId()), 'The role stays the administrator\'s.');
        $this->fixture([['slug' => $slug, 'name' => 'Both']])->registry->sync();

        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ADMIN], $this->role($accounts, (int) $manager->getId()), 'The variable takes back only what it gave.');
    }

    public function testATokenNeverTakesBackARoleAnAdministratorGave(): void
    {
        $signIn = $this->acme(managerRole: self::MANAGER_ROLE);
        $fixture = $this->fixture([], $signIn);
        $claims = $this->claims('named');
        $user = $fixture->accounts()->signIn($signIn, $claims);
        $userId = (int) $user->getId();
        $partner = $this->partners()->findBySlug('acme');
        self::assertInstanceOf(Partner::class, $partner);

        self::assertTrue($fixture->customers->setManager($userId, $partner, true, PartnerCustomer::ROLE_VIA_ADMIN, 1));
        $fixture->door->refreshed($signIn, $user, $claims + ['realm_access' => ['roles' => [self::MANAGER_ROLE]]]);
        $fixture->door->refreshed($signIn, $user, $claims);

        self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ADMIN], $this->role($fixture, $userId));
        self::assertFalse($fixture->customers->setManager($userId, $this->partners()->findOrCreate($this->slug('not-mine'), 'Not mine'), true, PartnerCustomer::ROLE_VIA_ADMIN, 1), 'Nobody manages a partner they are not a customer of.');
    }

    public function testErasingAnAccountRemovesItsLinkAndFreesItsPartners(): void
    {
        $fixture = $this->fixture();
        $distributor = $fixture->account($this->mail('leaving'));
        $partner = $this->partners()->findOrCreate($this->slug('orphan'), 'Orphan');
        $partner->setDistributorId((int) $distributor->getId());
        $this->partners()->save($partner);
        $fixture->customers->assign($distributor, $partner, 1);
        $customer = $fixture->account($this->mail('staying'));
        $fixture->customers->assign($customer, $partner, 1);

        self::getContainer()->get(PartnerEraser::class)->erase(new UserErasure((int) $distributor->getId(), (string) $distributor->getMail()));
        $this->em->clear();

        self::assertNull($fixture->customers->of((int) $distributor->getId()));
        $kept = $this->partners()->findBySlug($partner->getSlug());
        self::assertInstanceOf(Partner::class, $kept);
        self::assertNull($kept->getDistributorId(), 'The partner moves under the operator.');
        self::assertSame($kept->getId(), $this->linkOf($fixture, $customer)['partnerId']);
    }

    public function testTwoCustomersOfOnePartnerShareNoGroup(): void
    {
        $fixture = $this->fixture([], $this->acme());
        $groupsBefore = $this->rows('BGROUPS');
        $membersBefore = $this->rows('BGROUPMEMBERS');

        $fixture->accounts()->signIn($this->acme(), $this->claims('first'));
        $fixture->accounts()->signIn($this->acme(), $this->claims('second'));

        self::assertSame($groupsBefore, $this->rows('BGROUPS'), 'A partner is not a group.');
        self::assertSame($membersBefore, $this->rows('BGROUPMEMBERS'));
    }

    /**
     * @return array{0: string|null, 1: string|null} the role and who gave it
     */
    private function role(PartnerRegistryFixture $fixture, int $userId): array
    {
        $link = $fixture->customers->of($userId);

        return [$link['role'] ?? null, $link['roleVia'] ?? null];
    }

    /**
     * @return array{partnerId: int, via: string, role: string, roleVia: string|null, created: int}
     */
    private function linkOf(PartnerRegistryFixture $fixture, User $user): array
    {
        $link = $fixture->customers->of((int) $user->getId());
        self::assertNotNull($link, 'The account has no partner.');

        return $link;
    }

    /** The link service of a day on which no audit row can be written. */
    private function customersWithoutAnAuditLog(): PartnerCustomers
    {
        $audit = $this->createStub(AuditLogEntryRepository::class);
        $audit->method('append')->willThrowException(new \RuntimeException('The audit log is away.'));

        return new PartnerCustomers($this->links(), new AuditLogWriter($audit));
    }

    /** @return bool false when the change stopped at the audit row */
    private function changesWithoutAnAuditLog(\Closure $change): bool
    {
        try {
            $change();
        } catch (\RuntimeException) {
            return false;
        }

        return true;
    }

    private function assertRefused(PartnerRefusal $reason, \Closure $change): void
    {
        try {
            $change();
            self::fail('The change was not refused.');
        } catch (PartnerRefusedException $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    /**
     * @param list<array<string, mixed>>|string $partners
     */
    private function fixture(array|string $partners = [], OidcProvider ...$signIns): PartnerRegistryFixture
    {
        return new PartnerRegistryFixture(self::getContainer(), $partners, ...$signIns);
    }

    private function acme(string $managerRole = ''): OidcProvider
    {
        return OidcProvider::partner('acme', 'ACME', self::ACME, 'synaplan', 'test-partner-acme-secret', managerRole: $managerRole);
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

    private function mail(string $label): string
    {
        return $label.'-'.bin2hex(random_bytes(5)).'@example.test';
    }

    private function slug(string $label): string
    {
        return substr($label, 0, 16).'-'.bin2hex(random_bytes(4));
    }

    private function audited(string $action): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BAUDITLOG WHERE BACTION = :action', ['action' => $action]);
    }

    private function rows(string $table): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table);
    }

    private function partners(): PartnerRepository
    {
        return self::getContainer()->get(PartnerRepository::class);
    }

    private function links(): PartnerCustomerRepository
    {
        return self::getContainer()->get(PartnerCustomerRepository::class);
    }
}
