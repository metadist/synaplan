<?php

declare(strict_types=1);

namespace App\Tests\Integration\Iam;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Repository\AuditLogEntryRepository;
use App\Repository\PartnerCustomerRepository;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\Partner\PartnerAdmin;
use App\Service\Iam\Partner\PartnerCustomers;
use App\Service\Iam\Partner\PartnerRefusal;
use App\Service\Iam\Partner\PartnerRefusedException;
use App\Tests\Support\PartnerRegistryFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What an administrator changes in the registry, where two requests or the
 * environment could get in each other's way.
 */
final class PartnerAdminTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testAPartnerOfTheVariableIsNotMadeFromARequest(): void
    {
        $slug = $this->slug();
        // The variable names it, and nothing has written its row yet.
        $fixture = new PartnerRegistryFixture(self::getContainer(), [['slug' => $slug, 'name' => 'From the variable']]);

        $this->assertRefused(PartnerRefusal::FromEnvironment, fn (): Partner => $this->admin($fixture)->create(['slug' => $slug, 'name' => 'From a request', 'status' => 'paused'], 1));

        self::assertNull($this->partners()->findBySlug($slug));
    }

    public function testOfTwoRequestsThatAddAPartnerOneAddsIt(): void
    {
        $slug = $this->slug();
        $first = $this->partners()->insert($slug, 'First', Partner::STATUS_ACTIVE, 'ref-'.$slug, null);
        self::assertInstanceOf(Partner::class, $first);

        // The second request passed the same checks a moment earlier.
        self::assertNull($this->partners()->insert($slug, 'Second', Partner::STATUS_PAUSED, null, null), 'The slug is taken.');
        self::assertNull($this->partners()->insert($this->slug(), 'Third', Partner::STATUS_ACTIVE, 'ref-'.$slug, null), 'The affiliate reference is taken.');

        self::getContainer()->get(EntityManagerInterface::class)->refresh($first);
        self::assertSame('First', $first->getName());
        self::assertSame(Partner::STATUS_ACTIVE, $first->getStatus(), 'The second request changed nothing of the first one\'s partner.');
    }

    public function testNobodyBecomesACustomerOfAPartnerThatWasRemoved(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'Short-lived'], 1);
        $other = $admin->create(['slug' => $this->slug(), 'name' => 'Other'], 1);
        $late = $fixture->account('late-'.bin2hex(random_bytes(5)).'@example.test');
        $moved = $fixture->account('moved-'.bin2hex(random_bytes(5)).'@example.test');
        $fixture->customers->assign($moved, $other, 1);
        $id = (int) $partner->getId();
        $audited = $this->auditRows('partner.delete');

        $admin->remove($partner, 1);

        self::assertNull($this->partners()->find($id));
        self::assertSame($audited + 1, $this->auditRows('partner.delete'));
        // A request that read the partner before it was removed.
        $this->assertRefused(PartnerRefusal::NotFound, static fn (): bool => $fixture->customers->link($late, $partner, PartnerCustomer::VIA_ADMIN, 1));
        $this->assertRefused(PartnerRefusal::NotFound, static fn () => $fixture->customers->assign($moved, $partner, 1));
        self::assertNull($fixture->customers->of((int) $late->getId()), 'No link points at a partner that is gone.');
        self::assertSame((int) $other->getId(), $fixture->customers->of((int) $moved->getId())['partnerId'] ?? null);
    }

    public function testARequestRefusedForOneFieldChangesNone(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'As it was'], 1);

        $this->assertRefused(PartnerRefusal::Invalid, static fn (): Partner => $admin->update($partner, ['name' => 'Renamed', 'status' => 'closed'], 1));

        self::assertSame('As it was', $partner->getName(), 'The object says what the row says.');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame('As it was', $this->nameInTheRow($partner));
    }

    public function testAPartnerIsNotAddedOrChangedWithoutItsAuditRow(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $partner = $this->admin($fixture)->create(['slug' => $this->slug(), 'name' => 'As it was'], 1);
        $audit = $this->createStub(AuditLogEntryRepository::class);
        $audit->method('append')->willThrowException(new \RuntimeException('The audit log is away.'));
        $admin = new PartnerAdmin(
            $this->partners(),
            $fixture->registry,
            $fixture->customers,
            self::getContainer()->get(UserRepository::class),
            new AuditLogWriter($audit),
        );
        $slug = $this->slug();

        self::assertFalse($this->happens(static fn (): Partner => $admin->create(['slug' => $slug, 'name' => 'Never'], 1)));
        self::assertFalse($this->happens(static fn (): Partner => $admin->update($partner, ['name' => 'Renamed', 'status' => 'paused'], 1)));

        self::assertSame(0, (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM BPARTNERS WHERE BSLUG = :slug', ['slug' => $slug]));
        self::assertSame('As it was', $this->nameInTheRow($partner));
        self::assertSame('As it was', $partner->getName());
        self::assertFalse($partner->isPaused());
        // The retry, with the audit log back, adds the same slug.
        self::assertInstanceOf(Partner::class, $this->admin($fixture)->create(['slug' => $slug, 'name' => 'Now'], 1));
    }

    public function testAChangeKeepsWhatAnotherRequestWroteToAFieldItDoesNotName(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'As it was'], 1);
        $this->pauseBehindTheObject($partner);

        $admin->update($partner, ['name' => 'Renamed'], 1);

        self::assertSame('Renamed', $this->inTheRow($partner, 'BNAME'));
        self::assertSame(Partner::STATUS_PAUSED, $this->inTheRow($partner, 'BSTATUS'), 'A request that names the name alone does not resume the partner.');
        self::assertTrue($partner->isPaused(), 'The object says what the row says.');
    }

    public function testAPartnerThatWasRemovedIsNotChanged(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'Gone'], 1);
        $id = (int) $partner->getId();
        $this->connection()->executeStatement('DELETE FROM BPARTNERS WHERE BID = :id', ['id' => $id]);
        $audited = $this->auditRows('partner.update');

        $this->assertRefused(PartnerRefusal::NotFound, static fn (): Partner => $admin->update($partner, ['name' => 'Late'], 1));

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM BPARTNERS WHERE BID = :id', ['id' => $id]));
        self::assertSame($audited, $this->auditRows('partner.update'));
    }

    public function testAPartnerPausedSinceItWasLoadedTakesNoNewCustomer(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'Paused meanwhile'], 1);
        $other = $admin->create(['slug' => $this->slug(), 'name' => 'Other'], 1);
        $own = $fixture->account('own-'.bin2hex(random_bytes(5)).'@example.test');
        $new = $fixture->account('new-'.bin2hex(random_bytes(5)).'@example.test');
        $elsewhere = $fixture->account('elsewhere-'.bin2hex(random_bytes(5)).'@example.test');
        $fixture->customers->assign($own, $partner, 1);
        $fixture->customers->assign($elsewhere, $other, 1);
        $this->pauseBehindTheObject($partner);

        $this->assertRefused(PartnerRefusal::Paused, static fn (): array => $admin->assign($partner, $new->getMail(), 'customer', 1));
        $this->assertRefused(PartnerRefusal::Paused, static fn (): array => $admin->assign($partner, $elsewhere->getMail(), 'manager', 1));

        self::assertNull($fixture->customers->of((int) $new->getId()));
        self::assertSame((int) $other->getId(), $fixture->customers->of((int) $elsewhere->getId())['partnerId'] ?? null);
        // A paused partner keeps its own customers, and their roles change.
        self::assertSame(PartnerCustomer::ROLE_MANAGER, $admin->assign($partner, $own->getMail(), 'manager', 1)['role']);
    }

    public function testAnAccountIsNotLinkedOrMovedWithoutTheRoleThatWasAsked(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $partner = $this->admin($fixture)->create(['slug' => $this->slug(), 'name' => 'Asked'], 1);
        $other = $this->admin($fixture)->create(['slug' => $this->slug(), 'name' => 'Other'], 1);
        $new = $fixture->account('new-'.bin2hex(random_bytes(5)).'@example.test');
        $elsewhere = $fixture->account('elsewhere-'.bin2hex(random_bytes(5)).'@example.test');
        $fixture->customers->assign($elsewhere, $other, 1);
        // The audit log takes the row of the link and of the move, and is
        // away for the row of the role.
        $rows = self::getContainer()->get(AuditLogEntryRepository::class);
        $audit = $this->createStub(AuditLogEntryRepository::class);
        $audit->method('append')->willReturnCallback(static function (int $actorId, string $action, string $kind, string $id, ?array $subject, string $ip) use ($rows): void {
            if ('partner.update' === $action) {
                throw new \RuntimeException('The audit log is away.');
            }
            $rows->append($actorId, $action, $kind, $id, $subject, $ip);
        });
        $admin = new PartnerAdmin(
            $this->partners(),
            $fixture->registry,
            new PartnerCustomers(self::getContainer()->get(PartnerCustomerRepository::class), new AuditLogWriter($audit)),
            self::getContainer()->get(UserRepository::class),
            self::getContainer()->get(AuditLogWriter::class),
        );
        $audited = [$this->auditRows('partner.link'), $this->auditRows('partner.move')];

        self::assertFalse($this->happens(static fn (): array => $admin->assign($partner, $new->getMail(), 'manager', 1)));
        self::assertFalse($this->happens(static fn (): array => $admin->assign($partner, $elsewhere->getMail(), 'manager', 1)));

        self::assertNull($fixture->customers->of((int) $new->getId()), 'Not linked as a plain customer.');
        $kept = $fixture->customers->of((int) $elsewhere->getId());
        self::assertSame((int) $other->getId(), $kept['partnerId'] ?? null, 'Not moved as a plain customer.');
        self::assertSame($audited, [$this->auditRows('partner.link'), $this->auditRows('partner.move')]);
        // The retry, with the audit log back, links and moves with the role.
        foreach ([$new, $elsewhere] as $account) {
            $link = $this->admin($fixture)->assign($partner, $account->getMail(), 'manager', 1);
            self::assertSame([PartnerCustomer::ROLE_MANAGER, PartnerCustomer::ROLE_VIA_ADMIN], [$link['role'], $link['roleVia']]);
            self::assertSame((int) $partner->getId(), $fixture->customers->of((int) $account->getId())['partnerId'] ?? null);
        }
    }

    public function testAnAccountErasedWhileItIsLinkedGetsNoLink(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'Asked'], 1);
        $account = $fixture->account('erased-'.bin2hex(random_bytes(5)).'@example.test');
        $userId = (int) $account->getId();
        // The account is erased after the request loaded it.
        $this->connection()->executeStatement('DELETE FROM BUSER WHERE BID = :id', ['id' => $userId]);
        $audited = $this->auditRows('partner.link');

        $this->assertRefused(PartnerRefusal::AccountNotFound, static fn (): bool => $fixture->customers->link($account, $partner, PartnerCustomer::VIA_ADMIN, 1));
        $this->assertRefused(PartnerRefusal::AccountNotFound, static fn () => $fixture->customers->assign($account, $partner, 1, '', true));

        self::assertNull($fixture->customers->of($userId));
        self::assertSame($audited, $this->auditRows('partner.link'));
    }

    public function testALinkWhoseAccountIsGoneDoesNotKeepItsPartner(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'Left over'], 1);
        $id = (int) $partner->getId();
        $gone = 1 + (int) $this->connection()->fetchOne('SELECT COALESCE(MAX(BID), 0) FROM BUSER');
        // A link written in the moment its account was erased.
        $this->connection()->executeStatement(
            'INSERT INTO BPARTNERCUSTOMERS (BUSERID, BPARTNERID, BVIA, BROLE, BCREATED) VALUES (:userId, :partnerId, :via, :role, :now)',
            ['userId' => $gone, 'partnerId' => $id, 'via' => PartnerCustomer::VIA_ADMIN, 'role' => PartnerCustomer::ROLE_CUSTOMER, 'now' => time()],
        );

        self::assertSame(0, $fixture->customers->countOf($partner), 'Nobody is the customer.');
        $admin->remove($partner, 1);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM BPARTNERS WHERE BID = :id', ['id' => $id]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM BPARTNERCUSTOMERS WHERE BPARTNERID = :id', ['id' => $id]), 'Nothing is left of the partner.');
    }

    public function testAnAffiliateReferenceAnotherRequestTookIsNotWritten(): void
    {
        $taken = 'ref-'.bin2hex(random_bytes(4));
        self::assertInstanceOf(Partner::class, $this->partners()->insert($this->slug(), 'Holder', Partner::STATUS_ACTIVE, $taken, null));
        $late = $this->partners()->insert($this->slug(), 'Late', Partner::STATUS_ACTIVE, null, null);
        self::assertInstanceOf(Partner::class, $late);

        // The check a moment earlier saw the reference free.
        $late->setAffiliateRef($taken);
        try {
            $this->partners()->write($late);
            self::fail('Two partners hold one affiliate reference.');
        } catch (UniqueConstraintViolationException) {
        }

        self::assertNull($late->getAffiliateRef(), 'The object says what the row says.');
        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->isOpen());
    }

    public function testAnAccountIsTakenOutOfItsOwnPartnerOnly(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'Asked'], 1);
        $other = $admin->create(['slug' => $this->slug(), 'name' => 'Other'], 1);
        $customer = $fixture->account('customer-'.bin2hex(random_bytes(5)).'@example.test');
        $fixture->customers->assign($customer, $other, 1);

        $this->assertRefused(PartnerRefusal::AccountNotFound, static fn () => $admin->unlink($partner, (int) $customer->getId(), 1));
        self::assertSame((int) $other->getId(), $fixture->customers->of((int) $customer->getId())['partnerId'] ?? null);

        $admin->unlink($other, (int) $customer->getId(), 1);
        self::assertNull($fixture->customers->of((int) $customer->getId()));
    }

    public function testAPartnerWithACustomerStaysWithItsAuditTrail(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'In use'], 1);
        $fixture->customers->assign($fixture->account('customer-'.bin2hex(random_bytes(5)).'@example.test'), $partner, 1);
        $audited = $this->auditRows('partner.delete');

        $this->assertRefused(PartnerRefusal::InUse, static fn () => $admin->remove($partner, 1));

        self::assertInstanceOf(Partner::class, $this->partners()->find((int) $partner->getId()));
        self::assertSame($audited, $this->auditRows('partner.delete'));
    }

    private function admin(PartnerRegistryFixture $fixture): PartnerAdmin
    {
        return new PartnerAdmin(
            $this->partners(),
            $fixture->registry,
            $fixture->customers,
            self::getContainer()->get(UserRepository::class),
            self::getContainer()->get(AuditLogWriter::class),
        );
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

    /** @return bool false when the change stopped at the audit row */
    private function happens(\Closure $change): bool
    {
        try {
            $change();
        } catch (\RuntimeException $e) {
            self::assertSame('The audit log is away.', $e->getMessage());

            return false;
        }

        return true;
    }

    /** Another request pauses the partner after this one loaded it. */
    private function pauseBehindTheObject(Partner $partner): void
    {
        $this->connection()->executeStatement('UPDATE BPARTNERS SET BSTATUS = :status WHERE BID = :id', ['status' => Partner::STATUS_PAUSED, 'id' => $partner->getId()]);
        self::assertFalse($partner->isPaused(), 'The object is the one that was loaded before.');
    }

    private function nameInTheRow(Partner $partner): string
    {
        return $this->inTheRow($partner, 'BNAME');
    }

    /** @param 'BNAME'|'BSTATUS' $column */
    private function inTheRow(Partner $partner, string $column): string
    {
        return (string) $this->connection()->fetchOne('SELECT '.$column.' FROM BPARTNERS WHERE BID = :id', ['id' => $partner->getId()]);
    }

    private function auditRows(string $action): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM BAUDITLOG WHERE BACTION = :action', ['action' => $action]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    private function partners(): PartnerRepository
    {
        return self::getContainer()->get(PartnerRepository::class);
    }

    private function slug(): string
    {
        return 'admin-'.bin2hex(random_bytes(4));
    }
}
