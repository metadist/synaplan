<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\Subscription;
use App\Entity\User;
use App\Model\CreditPeriodTotals;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Repository\ConfigRepository;
use App\Repository\CreditPeriodRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Repository\UseLogRepository;
use App\Service\Billing\BillingMonth;
use App\Service\Billing\BillingSettings;
use App\Service\Billing\CostBudgetCalculator;
use App\Service\Billing\CreditLedger;
use App\Service\Billing\Reload\ReloadLimits;
use App\Service\Billing\Reload\ReloadSettings;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Money rules M5 and M6 on the real ledger tables: a paid reload is credit
 * of its amount, the credit outlives the billing month, and a month that
 * ended takes from it what its usage went over the included budget. Each
 * ended month is closed once, also when two requests close it at once.
 *
 * The reload and period rows are real. The plan row, the top-ups, and the
 * usage are doubles, so the test names its own figures per month.
 */
final class CreditLedgerTest extends KernelTestCase
{
    /** An account id no fixture uses; the two tables have no foreign key to BUSER. */
    private const USER = 990_000_011;

    /** A markup of 25 % keeps the figures round: a raw cost of 6.00 is 7.50 charged. */
    private const MARKUP_PERCENT = 25.0;

    private const DECEMBER_11 = '2026-12-11 12:00:00 UTC';
    private const JANUARY_15 = '2027-01-15 12:00:00 UTC';

    private BillingReloadRepository $reloads;
    private CreditPeriodRepository $periods;
    private Connection $connection;
    private MockClock $clock;

    /** The plan row's monthly budget in euros. */
    private string $included = '3.00';

    /** @var array<string, float> raw provider cost of a billing month, by the `Y-m-d` of its first day */
    private array $rawCost = [];

    /** @var array<string, float> top-ups bought in a billing month, by the `Y-m-d` of its first day */
    private array $topups = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->reloads = static::getContainer()->get(BillingReloadRepository::class);
        $this->periods = static::getContainer()->get(CreditPeriodRepository::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $this->clock = new MockClock(new \DateTimeImmutable(self::DECEMBER_11));
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testAReloadOfTenRaisesTheBudgetByTen(): void
    {
        $before = $this->budget();
        self::assertSame('3.00', $before['budget']);
        self::assertSame('0.00', $before['credit_balance']);

        $reload = $this->reloads->open(self::USER, '10.00', ReloadTrigger::Manual, $this->now());
        self::assertNotNull($reload);
        $pending = $this->budget();
        self::assertSame('3.00', $pending['budget'], 'a reload that is not paid is no credit');
        self::assertSame('pending', $pending['reload']['state']);

        self::assertTrue($this->reloads->markPaid($reload, 'in_test_ledger_1', $this->now()));
        $paid = $this->budget();

        self::assertSame('13.00', $paid['budget']);
        self::assertSame('3.00', $paid['included_budget']);
        self::assertSame('10.00', $paid['credit_balance'], 'the credit is the amount of the reload, which excludes tax');
        self::assertSame('13.00', $paid['remaining']);
        self::assertSame('none', $paid['reload']['state']);
        self::assertTrue($paid['allowed']);
    }

    public function testUnusedCreditStaysAfterTheBillingMonthTurns(): void
    {
        $this->payReload('10.00', 'in_test_ledger_2');
        $this->rawCost['2026-12-01'] = 1.60;
        self::assertSame('11.00', $this->budget()['remaining'], '13.00 minus 2.00 charged');

        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('10.00', $january['credit_balance'], 'December stayed inside its included budget');
        self::assertSame('13.00', $january['budget']);
        self::assertSame('0.00', $january['used_cost'], 'the included budget starts again');
        self::assertSame(
            [[
                'BPERIOD_START' => (string) strtotime('2026-12-01 00:00:00 UTC'),
                'BPERIOD_END' => (string) strtotime('2026-12-31 23:59:59 UTC'),
                'BINCLUDED' => '3.00',
                'BCHARGED' => '2.000000',
                'BCREDIT_USED' => '0.000000',
            ]],
            $this->periodRows(),
        );
    }

    public function testUsageBeyondTheIncludedBudgetUsesCredit(): void
    {
        $this->payReload('10.00', 'in_test_ledger_3');
        $this->rawCost['2026-12-01'] = 6.00;
        $december = $this->budget();
        self::assertSame('7.50', $december['used_cost']);
        self::assertSame('5.50', $december['remaining']);
        self::assertSame('10.00', $december['credit_balance'], 'the running month takes its credit when it closes');

        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('5.50', $january['credit_balance'], '7.50 charged minus 3.00 included took 4.50');
        self::assertSame('8.50', $january['budget']);
        self::assertSame('4.500000', $this->periodRows()[0]['BCREDIT_USED']);
    }

    public function testAMonthCannotUseMoreCreditThanTheAccountHolds(): void
    {
        $this->payReload('10.00', 'in_test_ledger_4');
        $this->rawCost['2026-12-01'] = 16.00;

        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('0.00', $january['credit_balance'], '20.00 charged is 17.00 over; only 10.00 was there');
        self::assertSame('3.00', $january['budget']);
        self::assertSame('10.000000', $this->periodRows()[0]['BCREDIT_USED']);
    }

    public function testThreeIdleMonthsCloseThreePeriodsOnceEach(): void
    {
        $this->payReload('10.00', 'in_test_ledger_5');

        $this->clock->modify('2027-03-15 12:00:00 UTC');
        $first = $this->budget();
        $second = $this->budget();

        self::assertSame('10.00', $first['credit_balance']);
        self::assertSame($first, $second);
        self::assertSame(
            ['2026-12-01', '2027-01-01', '2027-02-01'],
            array_map(static fn (array $row): string => gmdate('Y-m-d', (int) $row['BPERIOD_START']), $this->periodRows()),
        );
    }

    public function testTwoConcurrentClosesLeaveOneRow(): void
    {
        $start = (int) strtotime('2026-12-01 00:00:00 UTC');
        $end = (int) strtotime('2026-12-31 23:59:59 UTC');

        self::assertTrue($this->periods->close(self::USER, $start, $end, '3.00', '7.500000', '4.500000', $this->now()));
        self::assertFalse($this->periods->close(self::USER, $start, $end, '3.00', '9.000000', '6.000000', $this->now()), 'the second writer is refused');

        self::assertCount(1, $this->periodRows());
        self::assertSame('4.500000', $this->periodRows()[0]['BCREDIT_USED'], 'the figures of the first writer stand');
    }

    public function testARequestThatLosesTheRaceUsesTheWinnersRow(): void
    {
        $this->payReload('10.00', 'in_test_ledger_6');
        $this->rawCost['2026-12-01'] = 16.00;
        $this->clock->modify(self::JANUARY_15);

        // Another request closed December between this request's read and its write.
        $this->periods->close(self::USER, (int) strtotime('2026-12-01 00:00:00 UTC'), (int) strtotime('2026-12-31 23:59:59 UTC'), '3.00', '7.500000', '4.500000', $this->now());
        $january = $this->budget($this->periodsThatReadStaleOnce());

        self::assertCount(1, $this->periodRows());
        self::assertSame('4.500000', $this->periodRows()[0]['BCREDIT_USED']);
        self::assertSame('5.50', $january['credit_balance'], 'the balance follows the row that was written, not the one that lost');
    }

    public function testAMonthThatCouldNotBeClosedIsClosedByTheNextRead(): void
    {
        $this->payReload('10.00', 'in_test_ledger_12');
        $this->rawCost['2026-12-01'] = 6.00;
        $this->clock->modify(self::JANUARY_15);

        $lost = $this->budget($this->periodsThatLoseEveryWrite());
        self::assertSame([], $this->periodRows());
        self::assertSame('10.00', $lost['credit_balance'], 'the read still answers; December is not taken off yet');

        $next = $this->budget();
        self::assertCount(1, $this->periodRows());
        self::assertSame('5.50', $next['credit_balance']);
    }

    public function testCreditPaidAfterAMonthEndedIsNotSpentOnThatMonth(): void
    {
        $this->payReload('10.00', 'in_test_ledger_7');
        $this->rawCost['2026-12-01'] = 16.00;

        // No budget was read at the turn of the month; a second reload is paid in January.
        $this->clock->modify('2027-01-03 09:00:00 UTC');
        $this->payReload('10.00', 'in_test_ledger_8');
        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('10.000000', $this->periodRows()[0]['BCREDIT_USED'], 'December could only take what was paid by its end');
        self::assertSame('10.00', $january['credit_balance']);
    }

    public function testAMonthOnAnUnlimitedPlanUsesNoCredit(): void
    {
        $this->included = '0.00';
        $this->payReload('10.00', 'in_test_ledger_9');
        $this->rawCost['2026-12-01'] = 100.00;

        $this->clock->modify(self::JANUARY_15);
        $unlimited = $this->budget();
        $this->included = '3.00';
        $limited = $this->budget();

        self::assertTrue($unlimited['allowed']);
        self::assertSame('0.00', $unlimited['budget']);
        self::assertSame('0.000000', $this->periodRows()[0]['BCREDIT_USED']);
        self::assertSame('13.00', $limited['budget'], 'the credit is whole when the account moves to a plan with a budget');
    }

    public function testATopUpOfTheMonthIsSpentBeforeTheCredit(): void
    {
        $this->payReload('10.00', 'in_test_ledger_10');
        $this->topups['2026-12-01'] = 100.0;
        $this->rawCost['2026-12-01'] = 88.00;
        self::assertSame('113.00', $this->budget()['budget']);

        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('7.000000', $this->periodRows()[0]['BCREDIT_USED'], '110.00 charged, 3.00 included, 100.00 topped up');
        self::assertSame('3.00', $january['credit_balance']);
        self::assertSame('6.00', $january['budget'], 'the top-up ended with its month');
    }

    public function testAnAccountWithASubscriptionClosesItsOwnBillingMonths(): void
    {
        $anchored = $this->account(['subscription' => ['source' => 'stripe', 'subscription_start' => strtotime('2026-11-20 08:00:00 UTC')]]);
        $this->payReload('10.00', 'in_test_ledger_11');
        $this->rawCost['2026-11-20'] = 6.00;

        $this->clock->modify('2027-01-25 12:00:00 UTC');
        $status = $this->budget(user: $anchored);

        self::assertSame(
            [['2026-11-20', '2026-12-19'], ['2026-12-20', '2027-01-19']],
            array_map(
                static fn (array $row): array => [gmdate('Y-m-d', (int) $row['BPERIOD_START']), gmdate('Y-m-d', (int) $row['BPERIOD_END'])],
                $this->periodRows(),
            ),
        );
        self::assertSame('5.50', $status['credit_balance']);
        self::assertSame((int) strtotime('2027-01-20 00:00:00 UTC'), $status['period_start']);
    }

    public function testAnAccountThatNeverPaidAReloadWritesNoRows(): void
    {
        $this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, $this->now());
        $this->rawCost['2026-12-01'] = 16.00;

        $this->clock->modify('2027-03-15 12:00:00 UTC');
        $status = $this->budget();

        self::assertSame([], $this->periodRows());
        self::assertSame('0.00', $status['credit_balance']);
        self::assertSame('3.00', $status['budget']);
    }

    /**
     * The budget of the test account as the application reads it, over the
     * real ledger tables.
     *
     * @return array<string, mixed>
     */
    private function budget(?CreditPeriodRepository $periods = null, ?User $user = null): array
    {
        $plan = (new Subscription())
            ->setName('Plan')
            ->setLevel('PRO')
            ->setPriceMonthly('0.00')
            ->setPriceYearly('0.00')
            ->setDescription('')
            ->setCostBudgetMonthly($this->included);
        $subscriptions = $this->createStub(SubscriptionRepository::class);
        $subscriptions->method('findOneBy')->willReturn($plan);

        $topups = $this->createStub(TopupRepository::class);
        $topups->method('sumForUserInPeriod')->willReturnCallback(
            fn (int $userId, int $from, int $to): float => $this->topups[gmdate('Y-m-d', $from)] ?? 0.0,
        );
        $useLog = $this->createStub(UseLogRepository::class);
        $useLog->method('getTotalCostByUser')->willReturnCallback(
            fn (int $userId, int $from, int $to): float => $this->rawCost[gmdate('Y-m-d', $from)] ?? 0.0,
        );

        $month = new BillingMonth();
        $limits = new ReloadLimits(new BillingSettings($this->createStub(ConfigRepository::class), new NullLogger()), new NullLogger());
        $calculator = new CostBudgetCalculator(
            $subscriptions,
            $topups,
            $useLog,
            new CreditLedger($this->reloads, $periods ?? $this->periods, $useLog, $topups, $month),
            $month,
            new ReloadSettings($limits),
            $this->clock,
        );

        return $calculator->status($user ?? $this->account(), self::MARKUP_PERCENT);
    }

    /**
     * @param array<string, mixed> $paymentDetails
     */
    private function account(array $paymentDetails = []): User
    {
        $user = new User();
        $user->setUserLevel('PRO');
        $user->setPaymentDetails($paymentDetails);
        new \ReflectionProperty(User::class, 'id')->setValue($user, self::USER);

        return $user;
    }

    /** A reload that is opened and paid at the clock's time. */
    private function payReload(string $amount, string $invoiceId): void
    {
        $id = $this->reloads->open(self::USER, $amount, ReloadTrigger::Manual, $this->now());
        self::assertNotNull($id);
        self::assertTrue($this->reloads->markPaid($id, $invoiceId, $this->now()));
    }

    /**
     * The period repository as a request sees it that read the totals just
     * before another request wrote a month: its first read is out of date.
     */
    private function periodsThatReadStaleOnce(): CreditPeriodRepository
    {
        return new class(static::getContainer()->get(ManagerRegistry::class)) extends CreditPeriodRepository {
            private bool $stale = true;

            public function totalsFor(int $userId): CreditPeriodTotals
            {
                if ($this->stale) {
                    $this->stale = false;

                    return new CreditPeriodTotals('0.000000', null);
                }

                return parent::totalsFor($userId);
            }
        };
    }

    /** The period repository of a request whose write is lost and that nobody else wrote for. */
    private function periodsThatLoseEveryWrite(): CreditPeriodRepository
    {
        return new class(static::getContainer()->get(ManagerRegistry::class)) extends CreditPeriodRepository {
            public function close(int $userId, int $periodStart, int $periodEnd, string $included, string $charged, string $creditUsed, int $at): bool
            {
                return false;
            }
        };
    }

    /**
     * @return list<array<string, string>>
     */
    private function periodRows(): array
    {
        return array_map(
            static fn (array $row): array => array_map(strval(...), $row),
            $this->connection->fetchAllAssociative(
                'SELECT BPERIOD_START, BPERIOD_END, BINCLUDED, BCHARGED, BCREDIT_USED FROM BUSER_CREDIT_PERIODS WHERE BUSERID = ? ORDER BY BPERIOD_START',
                [self::USER],
            ),
        );
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private function cleanUp(): void
    {
        $this->connection->executeStatement('DELETE FROM BBILLING_RELOADS WHERE BUSERID = ?', [self::USER]);
        $this->connection->executeStatement('DELETE FROM BUSER_CREDIT_PERIODS WHERE BUSERID = ?', [self::USER]);
    }
}
