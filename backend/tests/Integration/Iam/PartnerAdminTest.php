<?php

declare(strict_types=1);

namespace App\Tests\Integration\Iam;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Repository\AuditLogEntryRepository;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\Partner\PartnerAdmin;
use App\Service\Iam\Partner\PartnerRefusal;
use App\Service\Iam\Partner\PartnerRefusedException;
use App\Tests\Support\PartnerRegistryFixture;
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

        $this->assertRefused(PartnerRefusal::FromEnvironment, fn () => $this->admin($fixture)->create(['slug' => $slug, 'name' => 'From a request', 'status' => 'paused'], 1));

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
        $this->assertRefused(PartnerRefusal::NotFound, static fn () => $fixture->customers->link($late, $partner, PartnerCustomer::VIA_ADMIN, 1));
        $this->assertRefused(PartnerRefusal::NotFound, static fn () => $fixture->customers->assign($moved, $partner, 1));
        self::assertNull($fixture->customers->of((int) $late->getId()), 'No link points at a partner that is gone.');
        self::assertSame((int) $other->getId(), $fixture->customers->of((int) $moved->getId())['partnerId'] ?? null);
    }

    public function testARequestRefusedForOneFieldChangesNone(): void
    {
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $admin = $this->admin($fixture);
        $partner = $admin->create(['slug' => $this->slug(), 'name' => 'As it was'], 1);

        $this->assertRefused(PartnerRefusal::Invalid, static fn () => $admin->update($partner, ['name' => 'Renamed', 'status' => 'closed'], 1));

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

        self::assertFalse($this->happens(static fn () => $admin->create(['slug' => $slug, 'name' => 'Never'], 1)));
        self::assertFalse($this->happens(static fn () => $admin->update($partner, ['name' => 'Renamed', 'status' => 'paused'], 1)));

        self::assertSame(0, (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM BPARTNERS WHERE BSLUG = :slug', ['slug' => $slug]));
        self::assertSame('As it was', $this->nameInTheRow($partner));
        self::assertSame('As it was', $partner->getName());
        self::assertFalse($partner->isPaused());
        // The retry, with the audit log back, adds the same slug.
        self::assertInstanceOf(Partner::class, $this->admin($fixture)->create(['slug' => $slug, 'name' => 'Now'], 1));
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

    private function nameInTheRow(Partner $partner): string
    {
        return (string) self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT BNAME FROM BPARTNERS WHERE BID = :id', ['id' => $partner->getId()]);
    }

    private function auditRows(string $action): int
    {
        return (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM BAUDITLOG WHERE BACTION = :action', ['action' => $action]);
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
