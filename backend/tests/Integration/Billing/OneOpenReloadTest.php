<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Model\ReloadStatus;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Money rule M3, kept by the database: an account has one reload in flight,
 * and one invoice is one reload. The two unique keys of BBILLING_RELOADS
 * decide it, so two workers that start at the same moment cannot both win.
 */
final class OneOpenReloadTest extends KernelTestCase
{
    /** Account ids no fixture uses; the table has no foreign key to BUSER. */
    private const USER = 990_000_001;
    private const OTHER_USER = 990_000_002;
    private const NOW = 1_797_000_000;

    private BillingReloadRepository $reloads;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->reloads = static::getContainer()->get(BillingReloadRepository::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testASecondOpenReloadForTheSameAccountIsRefused(): void
    {
        $first = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW);

        self::assertNotNull($first);
        self::assertNull($this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW + 1));
        self::assertNull($this->reloads->open(self::USER, '30.00', ReloadTrigger::Manual, self::NOW + 2), 'a reload by hand waits for the open one too');
        self::assertSame(1, $this->rowsOf(self::USER));
    }

    public function testTheUniqueKeyRefusesASecondOpenRowWhoeverWritesIt(): void
    {
        $this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->insertOpenRow(self::USER, ReloadStatus::Failed);
    }

    public function testEveryOpenStateTakesTheSlot(): void
    {
        foreach ([ReloadStatus::Pending, ReloadStatus::Failed, ReloadStatus::ActionRequired] as $status) {
            $this->cleanUp();
            $this->insertOpenRow(self::USER, $status);

            self::assertTrue($status->isOpen());
            self::assertNull($this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW), $status->value.' keeps the slot');
            self::assertSame($status, $this->reloads->totalsFor(self::USER)->open);
        }
    }

    public function testAnotherAccountHasItsOwnSlot(): void
    {
        self::assertNotNull($this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW));
        self::assertNotNull($this->reloads->open(self::OTHER_USER, '10.00', ReloadTrigger::Auto, self::NOW));
    }

    public function testAPaidReloadFreesTheSlot(): void
    {
        $first = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW);
        self::assertNotNull($first);

        self::assertTrue($this->reloads->markPaid($first, 'in_test_first', self::NOW + 5));
        self::assertNull($this->reloads->openFor(self::USER));
        self::assertNull($this->reloads->totalsFor(self::USER)->open);

        $second = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW + 10);
        self::assertNotNull($second);
        self::assertTrue($this->reloads->markPaid($second, 'in_test_second', self::NOW + 15));
        self::assertSame(2, $this->rowsOf(self::USER), 'any number of settled reloads stay beside each other');
        self::assertSame('20.00', $this->reloads->totalsFor(self::USER)->paid);
    }

    public function testAReloadIsPaidOnce(): void
    {
        $id = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Manual, self::NOW);
        self::assertNotNull($id);

        self::assertTrue($this->reloads->markPaid($id, 'in_test_once', self::NOW + 5));
        self::assertFalse($this->reloads->markPaid($id, 'in_test_once', self::NOW + 6), 'the same payment reported twice credits once');
        self::assertSame('10.00', $this->reloads->totalsFor(self::USER)->paid);
        self::assertSame(self::NOW + 5, $this->reloads->totalsFor(self::USER)->firstPaidAt);
    }

    public function testEveryOpenStateCanStillBePaidAndIsCreditedOnce(): void
    {
        // A charge that failed leaves an invoice the person can still pay.
        foreach ([ReloadStatus::Pending, ReloadStatus::Failed, ReloadStatus::ActionRequired] as $status) {
            $this->cleanUp();
            $this->insertOpenRow(self::USER, $status);
            $id = (int) $this->connection->lastInsertId();
            $invoice = 'in_test_open_'.$status->value;

            self::assertTrue($this->reloads->markPaid($id, $invoice, self::NOW + 5), $status->value.' is paid');
            self::assertFalse($this->reloads->markPaid($id, $invoice, self::NOW + 6), $status->value.' is credited once');
            self::assertSame('10.00', $this->reloads->totalsFor(self::USER)->paid);
            self::assertNull($this->reloads->openFor(self::USER), $status->value.' frees the slot when it is paid');
            self::assertNotNull($this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW + 10));
        }
    }

    public function testAVoidReloadIsNoCreditUntilItsInvoiceIsPaidAfterAll(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BBILLING_RELOADS (BUSERID, BAMOUNT, BSTATUS, BTRIGGER, BOPEN, BCREATED, BUPDATED) VALUES (?, ?, ?, ?, NULL, ?, ?)',
            [self::USER, '10.00', ReloadStatus::Void->value, ReloadTrigger::Auto->value, self::NOW, self::NOW],
        );
        $id = (int) $this->connection->lastInsertId();

        self::assertSame('0.00', $this->reloads->totalsFor(self::USER)->paid, 'a reload that was given up is no credit');
        self::assertNotNull($this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW + 1), 'and it holds no slot');

        // The money arrived all the same: the answer of the provider was lost when the reload was given up.
        self::assertTrue($this->reloads->markPaid($id, 'in_test_void', self::NOW + 5));
        self::assertFalse($this->reloads->markPaid($id, 'in_test_void', self::NOW + 6), 'credited once');
        self::assertSame('10.00', $this->reloads->totalsFor(self::USER)->paid);
        self::assertSame(ReloadStatus::Paid->value, $this->connection->fetchOne('SELECT BSTATUS FROM BBILLING_RELOADS WHERE BID = ?', [$id]));
        self::assertNotNull($this->reloads->openFor(self::USER), 'the reload that was started in the meantime is still open');
    }

    public function testOneInvoicePaysOneReload(): void
    {
        $first = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW);
        $other = $this->reloads->open(self::OTHER_USER, '50.00', ReloadTrigger::Auto, self::NOW);
        self::assertNotNull($first);
        self::assertNotNull($other);

        self::assertTrue($this->reloads->markPaid($first, 'in_test_shared', self::NOW + 5));
        self::assertFalse($this->reloads->markPaid($other, 'in_test_shared', self::NOW + 6), 'an invoice id is unique');
        self::assertSame('0.00', $this->reloads->totalsFor(self::OTHER_USER)->paid);
        self::assertSame(ReloadStatus::Pending, $this->reloads->totalsFor(self::OTHER_USER)->open);
    }

    public function testTheOpenReloadIsReadWithItsState(): void
    {
        $before = $this->reloads->openFor(self::USER);
        $id = $this->reloads->open(self::USER, '30.00', ReloadTrigger::Manual, self::NOW);
        $open = $this->reloads->openFor(self::USER);

        self::assertNull($before);
        self::assertNotNull($open);
        self::assertSame($id, $open->getId());
        self::assertSame('30.00', $open->getAmount());
        self::assertSame(ReloadStatus::Pending, $open->getStatus());
        self::assertSame(ReloadTrigger::Manual, $open->getTrigger());
        self::assertTrue($open->isOpen());
    }

    public function testOnlyAutomaticReloadsOfThePeriodCountAgainstTheCap(): void
    {
        $auto = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW);
        self::assertNotNull($auto);
        $this->reloads->markPaid($auto, 'in_test_auto', self::NOW + 1);
        $manual = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Manual, self::NOW + 2);
        self::assertNotNull($manual);
        $this->reloads->markPaid($manual, 'in_test_manual', self::NOW + 3);
        $this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, self::NOW + 4);

        self::assertSame(2, $this->reloads->countAutomaticInPeriod(self::USER, self::NOW, self::NOW + 100));
        self::assertSame(1, $this->reloads->countAutomaticInPeriod(self::USER, self::NOW + 4, self::NOW + 100));
        self::assertSame(0, $this->reloads->countAutomaticInPeriod(self::USER, self::NOW + 5, self::NOW + 100));
    }

    /** Writes an open row past the repository, the way a second writer would. */
    private function insertOpenRow(int $userId, ReloadStatus $status): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BBILLING_RELOADS (BUSERID, BAMOUNT, BSTATUS, BTRIGGER, BOPEN, BCREATED, BUPDATED) VALUES (?, ?, ?, ?, 1, ?, ?)',
            [$userId, '10.00', $status->value, ReloadTrigger::Auto->value, self::NOW, self::NOW],
        );
    }

    private function rowsOf(int $userId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BBILLING_RELOADS WHERE BUSERID = ?', [$userId]);
    }

    private function cleanUp(): void
    {
        $this->connection->executeStatement('DELETE FROM BBILLING_RELOADS WHERE BUSERID IN (?, ?)', [self::USER, self::OTHER_USER]);
    }
}
