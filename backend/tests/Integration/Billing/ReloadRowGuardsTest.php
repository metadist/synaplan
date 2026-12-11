<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\BillingReload;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the row of a reload answers to the code that charges it. Each
 * answer is one statement, so the database decides a race between two
 * requests: whether an open reload took an invoice, whether it is open with
 * that invoice at the moment of a charge, whether it is still as a request
 * read it when that request gives it up, and whether a reload that was
 * given up is paid by its own invoice after all.
 */
final class ReloadRowGuardsTest extends KernelTestCase
{
    /** An account id no fixture uses; the table has no foreign key to BUSER. */
    private const USER = 990_000_011;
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

    public function testAnOpenReloadSaysThatItTookItsInvoiceAlsoTwiceInOneSecond(): void
    {
        $id = $this->openReload();

        self::assertTrue($this->reloads->attachInvoice($id, 'in_test_guard', null, self::NOW), 'the draft');
        self::assertTrue($this->reloads->attachInvoice($id, 'in_test_guard', null, self::NOW), 'the same invoice, the same second, nothing new to store');
        self::assertTrue($this->reloads->attachInvoice($id, 'in_test_guard', 'https://invoice.example.test/in_test_guard', self::NOW));

        self::assertSame(self::NOW + 3, $this->reloads->byId($id)?->getUpdated(), 'every write moved the row forward');
        self::assertFalse($this->reloads->attachInvoice($id, 'in_test_another', null, self::NOW + 10), 'a reload keeps its one invoice');
        self::assertSame('in_test_guard', $this->reloads->byId($id)?->getStripeInvoiceId());
    }

    public function testAClosedReloadTakesNoInvoice(): void
    {
        $void = $this->openReload();
        $this->reloads->markVoid($void, self::NOW + 1);
        $paid = $this->openReload();
        $this->reloads->markPaid($paid, 'in_test_paid', self::NOW + 2);

        self::assertFalse($this->reloads->attachInvoice($void, 'in_test_late', null, self::NOW + 3), 'given up');
        self::assertFalse($this->reloads->attachInvoice($paid, 'in_test_paid', null, self::NOW + 3), 'paid, also by this invoice');
        self::assertNull($this->reloads->byId($void)?->getStripeInvoiceId());
    }

    public function testOnlyAnOpenReloadThatHoldsTheInvoiceIsReadForACharge(): void
    {
        $id = $this->openReload();

        self::assertNull($this->readForACharge($id, 'in_test_charge'), 'it holds no invoice yet');

        $this->reloads->attachInvoice($id, 'in_test_charge', 'https://invoice.example.test/in_test_charge', self::NOW + 1);

        self::assertSame($id, $this->readForACharge($id, 'in_test_charge'));
        self::assertNull($this->readForACharge($id, 'in_test_another'), 'another invoice');

        $this->reloads->markFailed($id, 'card_declined', self::NOW + 2);
        self::assertSame($id, $this->readForACharge($id, 'in_test_charge'), 'a failed reload is open and can be charged again');

        $this->reloads->markVoid($id, self::NOW + 3);
        self::assertNull($this->readForACharge($id, 'in_test_charge'), 'given up');
    }

    public function testAPaidReloadIsNotReadForACharge(): void
    {
        $id = $this->openReload();
        $this->reloads->attachInvoice($id, 'in_test_paid_once', null, self::NOW + 1);
        $this->reloads->markPaid($id, 'in_test_paid_once', self::NOW + 2);

        self::assertNull($this->readForACharge($id, 'in_test_paid_once'));
    }

    public function testAReloadIsGivenUpOnlyAsItWasRead(): void
    {
        $id = $this->openReload();
        $read = $this->stored($id);

        // Another request went on with it in the meantime.
        $this->reloads->attachInvoice($id, 'in_test_moved', null, self::NOW);

        self::assertFalse($this->reloads->markVoidUnlessMoved($id, $read->getUpdated(), self::NOW + 5), 'the row moved after it was read');
        self::assertTrue($this->stored($id)->isOpen());

        self::assertTrue($this->reloads->markVoidUnlessMoved($id, $this->stored($id)->getUpdated(), self::NOW + 6));
        self::assertFalse($this->stored($id)->isOpen());
        self::assertFalse($this->reloads->markVoidUnlessMoved($id, self::NOW + 6, self::NOW + 7), 'a closed reload is not given up again');
    }

    public function testAReloadThatWasGivenUpIsPaidOnceByTheInvoiceItHoldsAndTakesNoSlot(): void
    {
        $givenUp = $this->openReload();
        $this->reloads->attachInvoice($givenUp, 'in_test_given_up', null, self::NOW + 1);
        $this->reloads->markVoid($givenUp, self::NOW + 2);
        $next = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Manual, self::NOW + 3);
        self::assertNotNull($next, 'the person started a new reload after the give-up');

        self::assertFalse($this->reloads->markPaid($givenUp, 'in_test_another', self::NOW + 4), 'another invoice than the one it holds');
        self::assertSame('0.00', $this->reloads->totalsFor(self::USER)->paid);

        self::assertTrue($this->reloads->markPaid($givenUp, 'in_test_given_up', self::NOW + 5), 'its own invoice was paid all the same');
        self::assertFalse($this->reloads->markPaid($givenUp, 'in_test_given_up', self::NOW + 6), 'credited once');

        self::assertSame('10.00', $this->reloads->totalsFor(self::USER)->paid);
        self::assertSame(self::NOW + 5, $this->stored($givenUp)->getUpdated(), 'it counts from the second it was paid');
        self::assertSame($next, $this->reloads->openFor(self::USER)?->getId(), 'the open reload keeps the slot');
        self::assertTrue($this->stored($next)->isOpen());
    }

    public function testAReloadThatWasGivenUpBeforeItHeldAnInvoiceIsPaidByTheInvoiceThatNamesIt(): void
    {
        $givenUp = $this->openReload();
        $this->reloads->markVoid($givenUp, self::NOW + 1);

        self::assertTrue($this->reloads->markPaid($givenUp, 'in_test_never_stored', self::NOW + 2));
        self::assertSame('in_test_never_stored', $this->stored($givenUp)->getStripeInvoiceId());
        self::assertFalse($this->reloads->markPaid($givenUp, 'in_test_a_second_one', self::NOW + 3), 'a reload is paid by one invoice');
        self::assertSame('10.00', $this->reloads->totalsFor(self::USER)->paid);
    }

    /**
     * The id of the reload a charge would read for this invoice, or null
     * when the row is not open with it.
     *
     * @phpstan-impure the answer changes with every write to the row
     */
    private function readForACharge(int $id, string $invoiceId): ?int
    {
        return $this->reloads->openHolding($id, $invoiceId)?->getId();
    }

    /**
     * The row as it is stored now.
     *
     * @phpstan-impure every call reads the table again
     */
    private function stored(int $id): BillingReload
    {
        $row = $this->reloads->byId($id);
        self::assertInstanceOf(BillingReload::class, $row);

        return $row;
    }

    private function openReload(): int
    {
        $this->connection->executeStatement('UPDATE BBILLING_RELOADS SET BOPEN = NULL WHERE BUSERID = ?', [self::USER]);
        $id = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Manual, self::NOW);
        self::assertNotNull($id);

        return $id;
    }

    private function cleanUp(): void
    {
        $this->connection->executeStatement('DELETE FROM BBILLING_RELOADS WHERE BUSERID = ?', [self::USER]);
    }
}
