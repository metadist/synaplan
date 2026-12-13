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
use App\Service\Billing\StripeEntitlement;
use App\Service\Iam\LevelGrantService;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Money rules M5 and M6 on the real ledger tables: a paid reload is credit
 * of its amount, the credit outlives the billing month, and a month that
 * ended takes from it what its usage went over the budget that month
 * included. Each ended month is closed once, also when two requests close it
 * at once, and with the included budget it had while it ran.
 *
 * The reload and period rows are real. The plan rows, the top-ups, and the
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

    /** The level of the test account. */
    private string $level = 'PRO';

    /** @var array<string, string> the monthly budget in euros of each level that has a plan row */
    private array $plans = ['PRO' => '3.00'];

    /** @var array<string, float> raw provider cost of a billing month, by the `Y-m-d` of its first day */
    private array $rawCost = [];

    /** @var array<int, float> raw provider cost by the second it was stamped, read for a span the monthly figures above do not name */
    private array $usage = [];

    /** @var array<string, float> top-ups bought in a billing month, by the `Y-m-d` of its first day */
    private array $topups = [];

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> what the ledger logged */
    private array $logRecords = [];

    private AbstractLogger $log;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->logRecords = [];
        $this->log = new class(function (string $level, string $message, array $context): void {
            $this->logRecords[] = ['level' => $level, 'message' => $message, 'context' => $context];
        }) extends AbstractLogger {
            public function __construct(private readonly \Closure $record)
            {
            }

            /**
             * @param array<string, mixed> $context
             */
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ($this->record)((string) $level, (string) $message, $context);
            }
        };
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
            $this->closedRows(),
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
        self::assertSame('4.500000', $this->closedRows()[0]['BCREDIT_USED']);
    }

    public function testAMonthCannotUseMoreCreditThanTheAccountHolds(): void
    {
        $this->payReload('10.00', 'in_test_ledger_4');
        $this->rawCost['2026-12-01'] = 16.00;

        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('0.00', $january['credit_balance'], '20.00 charged is 17.00 over; only 10.00 was there');
        self::assertSame('3.00', $january['budget']);
        self::assertSame('10.000000', $this->closedRows()[0]['BCREDIT_USED']);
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
            array_map(static fn (array $row): string => gmdate('Y-m-d', (int) $row['BPERIOD_START']), $this->closedRows()),
        );
        self::assertSame(
            ['2027-03-01'],
            array_map(static fn (array $row): string => gmdate('Y-m-d', (int) $row['BPERIOD_START']), $this->openRows()),
            'the running month has one open row, written once',
        );
    }

    public function testTwoConcurrentClosesLeaveOneRow(): void
    {
        $start = (int) strtotime('2026-12-01 00:00:00 UTC');
        $end = (int) strtotime('2026-12-31 23:59:59 UTC');

        self::assertTrue($this->periods->open(self::USER, $start, $end, '3.00', $this->now()));
        self::assertFalse($this->periods->open(self::USER, $start, $end, '50.00', $this->now()), 'the month has its row');
        self::assertTrue($this->periods->close(self::USER, $start, '7.500000', '4.500000'));
        self::assertFalse($this->periods->close(self::USER, $start, '9.000000', '6.000000'), 'the second writer is refused');

        self::assertCount(1, $this->allRows());
        self::assertSame('3.00', $this->closedRows()[0]['BINCLUDED']);
        self::assertSame('4.500000', $this->closedRows()[0]['BCREDIT_USED'], 'the figures of the first writer stand');
    }

    public function testTwoConcurrentClosesOfAMonthWithoutARowLeaveOneRow(): void
    {
        $start = (int) strtotime('2026-12-01 00:00:00 UTC');
        $end = (int) strtotime('2026-12-31 23:59:59 UTC');

        self::assertTrue($this->periods->addClosed(self::USER, $start, $end, '3.00', '7.500000', '4.500000', $this->now()));
        self::assertFalse($this->periods->addClosed(self::USER, $start, $end, '3.00', '9.000000', '6.000000', $this->now()), 'the second writer is refused');
        self::assertFalse($this->periods->close(self::USER, $start, '9.000000', '6.000000'), 'a closed month is not closed again');
        $this->periods->follow(self::USER, $start, '50.00');

        self::assertCount(1, $this->allRows());
        self::assertSame('3.00', $this->closedRows()[0]['BINCLUDED'], 'a closed month keeps the budget it was closed with');
        self::assertSame('4.500000', $this->closedRows()[0]['BCREDIT_USED']);
    }

    public function testARequestThatLosesTheRaceUsesTheWinnersRow(): void
    {
        $this->payReload('10.00', 'in_test_ledger_6');
        $this->rawCost['2026-12-01'] = 16.00;
        $this->clock->modify(self::JANUARY_15);

        // Another request closed December between this request's read and its write.
        $this->periods->addClosed(self::USER, (int) strtotime('2026-12-01 00:00:00 UTC'), (int) strtotime('2026-12-31 23:59:59 UTC'), '3.00', '7.500000', '4.500000', $this->now());
        $january = $this->budget($this->periodsThatReadStaleOnce());

        self::assertCount(1, $this->closedRows());
        self::assertSame('4.500000', $this->closedRows()[0]['BCREDIT_USED']);
        self::assertSame('5.50', $january['credit_balance'], 'the balance follows the row that was written, not the one that lost');
    }

    public function testARequestThatLosesTheRaceForAnOpenMonthUsesTheWinnersRow(): void
    {
        $this->payReload('10.00', 'in_test_ledger_13');
        $this->rawCost['2026-12-01'] = 16.00;
        $this->budget();
        $this->clock->modify(self::JANUARY_15);

        // Another request closed December's open row between this request's reads and its write.
        self::assertTrue($this->periods->close(self::USER, (int) strtotime('2026-12-01 00:00:00 UTC'), '7.500000', '4.500000'));
        $january = $this->budget($this->periodsThatReadStaleOnce(withItsOpenRow: true));

        self::assertCount(1, $this->closedRows());
        self::assertSame('4.500000', $this->closedRows()[0]['BCREDIT_USED']);
        self::assertSame('5.50', $january['credit_balance']);
    }

    public function testAMonthThatCouldNotBeClosedIsClosedByTheNextRead(): void
    {
        $this->payReload('10.00', 'in_test_ledger_12');
        $this->rawCost['2026-12-01'] = 6.00;
        $this->clock->modify(self::JANUARY_15);

        $lost = $this->budget($this->periodsThatLoseEveryWrite());
        self::assertSame([], $this->allRows());
        self::assertSame('0.00', $lost['credit_balance'], 'the read still answers, without the credit December has not taken off yet');
        self::assertSame('3.00', $lost['budget']);
        self::assertSame(
            [['warning', self::USER, (int) strtotime('2026-12-01 00:00:00 UTC')]],
            array_map(static fn (array $record): array => [$record['level'], $record['context']['user_id'] ?? null, $record['context']['period_start'] ?? null], $this->logRecords),
        );

        $next = $this->budget();
        self::assertCount(1, $this->closedRows());
        self::assertSame('5.50', $next['credit_balance']);
    }

    public function testAMonthAboveWhatTheLedgerStoresTakesAllItsCredit(): void
    {
        $this->plans['PRO'] = '1000000.00';
        $this->payReload('10.00', 'in_test_ledger_22');
        // 800,008.00 raw is 1,000,010.00 charged with the markup.
        $this->rawCost['2026-12-01'] = 800_008.00;
        $this->budget();

        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('10.000000', $this->closedRows()[0]['BCREDIT_USED'], 'a charge cut to what the row holds would stay under the budget and take nothing');
        self::assertSame('999999.999999', $this->closedRows()[0]['BCHARGED'], 'the row keeps the largest figure it holds');
        self::assertSame('0.00', $january['credit_balance']);
        self::assertSame(
            [['warning', self::USER]],
            array_map(static fn (array $record): array => [$record['level'], $record['context']['user_id'] ?? null], $this->logRecords),
        );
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

        self::assertSame('10.000000', $this->closedRows()[0]['BCREDIT_USED'], 'December could only take what was paid by its end');
        self::assertSame('10.00', $january['credit_balance']);
    }

    public function testAMonthOnAnUnlimitedPlanUsesNoCredit(): void
    {
        $this->plans['PRO'] = '0.00';
        $this->payReload('10.00', 'in_test_ledger_9');
        $this->rawCost['2026-12-01'] = 160.00;
        self::assertTrue($this->budget()['allowed']);

        // The plan gets a budget after December has ended.
        $this->clock->modify(self::JANUARY_15);
        $this->plans['PRO'] = '3.00';
        $limited = $this->budget();

        self::assertSame('0.00', $this->closedRows()[0]['BINCLUDED']);
        self::assertSame('0.000000', $this->closedRows()[0]['BCREDIT_USED'], 'December had no limit, so 200.00 charged used no credit');
        self::assertSame('13.00', $limited['budget'], 'the credit is whole when the account moves to a plan with a budget');
    }

    public function testADowngradeAtTheTurnOfTheMonthDoesNotTakeUnusedCredit(): void
    {
        $this->plans = ['BUSINESS' => '50.00', 'PRO' => '3.00'];
        $this->level = 'BUSINESS';
        $this->payReload('10.00', 'in_test_ledger_14');
        $this->rawCost['2026-12-01'] = 32.00;
        self::assertSame('20.00', $this->budget()['remaining'], '50.00 included plus 10.00 credit, 40.00 charged');

        // The plan changes at renewal, before the budget is read in January.
        $this->level = 'PRO';
        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('50.00', $this->closedRows()[0]['BINCLUDED'], 'December is closed with what December included');
        self::assertSame('0.000000', $this->closedRows()[0]['BCREDIT_USED']);
        self::assertSame('10.00', $january['credit_balance'], 'credit that was paid for and not used is still there');
        self::assertSame('13.00', $january['budget']);
    }

    public function testASubscriptionThatEndedDoesNotHandSpentCreditBack(): void
    {
        $this->plans = ['BUSINESS' => '50.00'];
        $this->level = 'BUSINESS';
        $this->payReload('10.00', 'in_test_ledger_15');
        $this->rawCost['2026-12-01'] = 46.40;
        self::assertSame('2.00', $this->budget()['remaining'], '60.00 to spend, 58.00 charged');

        // The subscription ends; the account falls to a level without a plan row.
        $this->level = 'NEW';
        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('0.00', $january['included_budget']);
        self::assertSame('8.000000', $this->closedRows()[0]['BCREDIT_USED'], '58.00 charged on 50.00 included');
        self::assertSame('2.00', $january['credit_balance']);
    }

    public function testAPlanBudgetEditedAfterTheMonthEndedDoesNotChangeThatMonth(): void
    {
        $this->plans['PRO'] = '50.00';
        $this->payReload('10.00', 'in_test_ledger_16');
        $this->rawCost['2026-12-01'] = 32.00;
        $this->budget();

        // An operator lowers the budget of the plan in January, for every account on it.
        $this->clock->modify('2027-01-10 09:00:00 UTC');
        $this->plans['PRO'] = '3.00';
        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('50.00', $this->closedRows()[0]['BINCLUDED']);
        self::assertSame('0.000000', $this->closedRows()[0]['BCREDIT_USED']);
        self::assertSame('10.00', $january['credit_balance']);
        self::assertSame('3.00', $this->openRows()[0]['BINCLUDED'], 'January runs on the edited budget');
    }

    public function testAnUpgradeInsideTheMonthCountsForThatMonth(): void
    {
        $this->plans = ['PRO' => '3.00', 'BUSINESS' => '50.00'];
        $this->payReload('10.00', 'in_test_ledger_17');
        $this->rawCost['2026-12-01'] = 2.00;
        $this->budget();
        self::assertSame('3.00', $this->openRows()[0]['BINCLUDED']);

        // The account moves to the larger plan on 20 December and uses it.
        $this->clock->modify('2026-12-20 10:00:00 UTC');
        $this->level = 'BUSINESS';
        $this->rawCost['2026-12-01'] = 32.00;
        self::assertSame('20.00', $this->budget()['remaining']);
        self::assertSame('50.00', $this->openRows()[0]['BINCLUDED'], 'the open month follows the plan');

        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('50.00', $this->closedRows()[0]['BINCLUDED']);
        self::assertSame('0.000000', $this->closedRows()[0]['BCREDIT_USED'], '40.00 charged stayed inside the 50.00 the month ended with');
        self::assertSame('10.00', $january['credit_balance']);
    }

    public function testTheOpenMonthIsWrittenOnceAndAgainOnlyWhenItsBudgetChanges(): void
    {
        $this->payReload('10.00', 'in_test_ledger_18');
        $counting = $this->periodsThatCountWrites();

        $this->budget($counting);
        $this->budget($counting);
        $this->budget($counting);
        self::assertSame(['open' => 1, 'follow' => 0], $counting->writes);

        $this->plans['PRO'] = '5.00';
        $this->budget($counting);
        $this->budget($counting);
        self::assertSame(['open' => 1, 'follow' => 1], $counting->writes);
        self::assertSame('5.00', $this->openRows()[0]['BINCLUDED']);
    }

    public function testAMonthThatWasNeverReadIsClosedWithTheBudgetOfTheDayItIsClosed(): void
    {
        $this->plans = ['BUSINESS' => '50.00', 'PRO' => '3.00'];
        $this->level = 'BUSINESS';
        $this->payReload('10.00', 'in_test_ledger_19');
        $this->rawCost['2026-12-01'] = 32.00;

        // Nobody read the budget in December, so the month kept no figure of its own.
        $this->level = 'PRO';
        $this->clock->modify(self::JANUARY_15);
        $this->budget();

        self::assertSame('3.00', $this->closedRows()[0]['BINCLUDED']);
        self::assertSame('10.000000', $this->closedRows()[0]['BCREDIT_USED']);
    }

    public function testATopUpOfTheMonthIsSpentBeforeTheCredit(): void
    {
        $this->payReload('10.00', 'in_test_ledger_10');
        $this->topups['2026-12-01'] = 100.0;
        $this->rawCost['2026-12-01'] = 88.00;
        self::assertSame('113.00', $this->budget()['budget']);

        $this->clock->modify(self::JANUARY_15);
        $january = $this->budget();

        self::assertSame('7.000000', $this->closedRows()[0]['BCREDIT_USED'], '110.00 charged, 3.00 included, 100.00 topped up');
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
                $this->closedRows(),
            ),
        );
        self::assertSame('5.50', $status['credit_balance']);
        self::assertSame((int) strtotime('2027-01-20 00:00:00 UTC'), $status['period_start']);
    }

    public function testABillingDayThatMovesLeavesTheRecordedMonthAsItWas(): void
    {
        $this->plans = ['NEW' => '1.00', 'PRO' => '3.00'];
        $this->level = 'NEW';
        $this->clock->modify('2026-11-15 12:00:00 UTC');
        $this->payReload('20.00', 'in_test_ledger_20');
        $this->rawCost = ['2026-11-01' => 2.40, '2026-12-01' => 2.40, '2027-01-01' => 1.60, '2027-01-05' => 6.00];
        $this->budget();

        // November is closed and December is recorded with its open row.
        $this->clock->modify(self::DECEMBER_11);
        $this->budget();
        self::assertSame(['2026-12-01' => '2026-12-31'], $this->spans($this->openRows()));

        // A subscription that began on 5 January moves the billing day.
        $this->level = 'PRO';
        $anchored = $this->account(['subscription' => [
            'source' => 'stripe',
            'stripe_subscription_id' => 'sub_test_moved_billing_day',
            'status' => 'active',
            'plan' => 'PRO',
            'subscription_start' => strtotime('2027-01-05 08:00:00 UTC'),
        ]]);
        $this->clock->modify('2027-02-10 12:00:00 UTC');
        $status = $this->budget(user: $anchored);

        self::assertSame(
            ['2026-11-01' => '2026-11-30', '2026-12-01' => '2026-12-31', '2027-01-01' => '2027-01-04', '2027-01-05' => '2027-02-04'],
            $this->spans($this->closedRows()),
            'December closes once on its own end; the days up to the new billing day are a month of their own',
        );
        self::assertSame(['1.00', '1.00', '1.00', '3.00'], array_column($this->closedRows(), 'BINCLUDED'), 'the days before the subscription had the free budget');
        self::assertSame(['2.000000', '2.000000', '1.000000', '4.500000'], array_column($this->closedRows(), 'BCREDIT_USED'));
        self::assertSame(['2027-02-05' => '2027-03-04'], $this->spans($this->openRows()));
        self::assertSame('10.50', $status['credit_balance'], '20.00 paid, 9.50 used');
    }

    public function testABillingDayThatMovesInTheFirstMonthKeepsItsRow(): void
    {
        $this->payReload('10.00', 'in_test_ledger_21');
        $this->rawCost['2026-12-01'] = 6.00;
        $this->budget();

        $anchored = $this->account(['subscription' => [
            'source' => 'stripe',
            'stripe_subscription_id' => 'sub_test_moved_first_month',
            'status' => 'active',
            'plan' => 'PRO',
            'subscription_start' => strtotime('2026-12-20 08:00:00 UTC'),
        ]]);
        $this->clock->modify('2027-01-25 12:00:00 UTC');
        $status = $this->budget(user: $anchored);

        self::assertSame(['2026-12-01' => '2026-12-31', '2027-01-01' => '2027-01-19'], $this->spans($this->closedRows()));
        self::assertSame(['2027-01-20' => '2027-02-19'], $this->spans($this->openRows()));
        self::assertSame('5.50', $status['credit_balance'], 'December took 4.50 once');
    }

    public function testTheRunningMonthStartsAfterAClosedMonthThatEndsLaterThanTheBillingDay(): void
    {
        $this->payReload('10.00', 'in_test_ledger_22');
        // December is recorded as a calendar month.
        $this->budget();
        $this->usage = [(int) strtotime('2026-12-25 10:00:00 UTC') => 6.00];

        // A subscription that began on 20 December moves the billing day.
        $anchored = $this->account(['subscription' => [
            'source' => 'stripe',
            'stripe_subscription_id' => 'sub_test_running_after_closed',
            'status' => 'active',
            'plan' => 'PRO',
            'subscription_start' => strtotime('2026-12-20 08:00:00 UTC'),
        ]]);
        $this->clock->modify('2027-01-02 12:00:00 UTC');
        $status = $this->budget(user: $anchored);

        self::assertSame(['2026-12-01' => '2026-12-31'], $this->spans($this->closedRows()));
        self::assertSame(['4.500000'], array_column($this->closedRows(), 'BCREDIT_USED'), 'the usage of 25 December went over the included budget of December');
        self::assertSame((int) strtotime('2027-01-01 00:00:00 UTC'), $status['period_start'], 'not 20 December: those days are in the closed month');
        self::assertSame((int) strtotime('2027-01-19 23:59:59 UTC'), $status['period_end']);
        self::assertSame('0.00', $status['used_cost'], 'the usage of 25 December counts once, in December');
        self::assertSame('5.50', $status['credit_balance']);
        self::assertSame('8.50', $status['remaining']);
        self::assertTrue($status['allowed']);
    }

    public function testAMonthWithoutARowAfterTheFirstStartOfARenewedSubscriptionHasThePlanBudget(): void
    {
        $this->plans = ['NEW' => '1.00', 'PRO' => '3.00'];
        $this->clock->modify('2026-10-10 12:00:00 UTC');
        $this->payReload('10.00', 'in_test_ledger_23');
        $this->rawCost = ['2026-10-05' => 2.40, '2026-11-05' => 2.40];

        // Nobody read the budget for two months, and the subscription was renewed twice meanwhile.
        $renewed = $this->account(['subscription' => [
            'source' => 'stripe',
            'stripe_subscription_id' => 'sub_test_renewed_twice',
            'status' => 'active',
            'plan' => 'PRO',
            'subscription_start' => strtotime('2026-12-05 08:00:00 UTC'),
            StripeEntitlement::FIRST_START_KEY => strtotime('2026-10-05 08:00:00 UTC'),
        ]]);
        $this->clock->modify('2026-12-10 12:00:00 UTC');
        $status = $this->budget(user: $renewed);

        self::assertSame(['2026-10-05' => '2026-11-04', '2026-11-05' => '2026-12-04'], $this->spans($this->closedRows()));
        self::assertSame(['3.00', '3.00'], array_column($this->closedRows(), 'BINCLUDED'), 'both months ran on the subscription');
        self::assertSame(['0.000000', '0.000000'], array_column($this->closedRows(), 'BCREDIT_USED'));
        self::assertSame('10.00', $status['credit_balance']);
    }

    public function testAnAccountThatNeverPaidAReloadWritesNoRows(): void
    {
        $this->reloads->open(self::USER, '10.00', ReloadTrigger::Auto, $this->now());
        $this->rawCost['2026-12-01'] = 16.00;

        $this->clock->modify('2027-03-15 12:00:00 UTC');
        $status = $this->budget();

        self::assertSame([], $this->allRows());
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
        $subscriptions = $this->createStub(SubscriptionRepository::class);
        $subscriptions->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Subscription => $this->plan((string) $criteria['level']));

        $topups = $this->createStub(TopupRepository::class);
        $topups->method('sumForUserInPeriod')->willReturnCallback(
            fn (int $userId, int $from, int $to): float => $this->topups[gmdate('Y-m-d', $from)] ?? 0.0,
        );
        $useLog = $this->createStub(UseLogRepository::class);
        $useLog->method('getTotalCostByUser')->willReturnCallback(
            fn (int $userId, int $from, int $to): float => $this->rawCost[gmdate('Y-m-d', $from)] ?? array_sum(
                array_filter($this->usage, static fn (int $at): bool => $at >= $from && $at <= $to, \ARRAY_FILTER_USE_KEY),
            ),
        );

        $month = new BillingMonth();
        $limits = new ReloadLimits(new BillingSettings($this->createStub(ConfigRepository::class), new NullLogger()), new NullLogger());
        $calculator = new CostBudgetCalculator(
            $subscriptions,
            $topups,
            $useLog,
            new CreditLedger(
                $this->reloads,
                $periods ?? $this->periods,
                $useLog,
                $topups,
                $month,
                $subscriptions,
                static::getContainer()->get(LevelGrantService::class),
                $this->log,
            ),
            $month,
            new ReloadSettings($limits),
            $this->clock,
        );

        return $calculator->status($user ?? $this->account(), self::MARKUP_PERCENT);
    }

    /** The plan row of $level, or null for a level without one. */
    private function plan(string $level): ?Subscription
    {
        if (!isset($this->plans[$level])) {
            return null;
        }

        return (new Subscription())
            ->setName('Plan')
            ->setLevel($level)
            ->setPriceMonthly('0.00')
            ->setPriceYearly('0.00')
            ->setDescription('')
            ->setCostBudgetMonthly($this->plans[$level]);
    }

    /**
     * @param array<string, mixed> $paymentDetails
     */
    private function account(array $paymentDetails = []): User
    {
        $user = new User();
        $user->setUserLevel($this->level);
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
     * The period repository as a request sees it that read the ledger just
     * before another request closed December: its first read of the totals
     * is out of date, and with $withItsOpenRow its first read of the month's
     * open row too.
     */
    private function periodsThatReadStaleOnce(bool $withItsOpenRow = false): CreditPeriodRepository
    {
        $periods = new class(static::getContainer()->get(ManagerRegistry::class)) extends CreditPeriodRepository {
            public bool $staleTotals = true;
            public bool $staleMonth = false;

            public function totalsFor(int $userId): CreditPeriodTotals
            {
                if ($this->staleTotals) {
                    $this->staleTotals = false;

                    return new CreditPeriodTotals('0.000000', null);
                }

                return parent::totalsFor($userId);
            }

            public function openMonthFrom(int $userId, int $from): ?array
            {
                if ($this->staleMonth) {
                    $this->staleMonth = false;

                    return ['start' => (int) strtotime('2026-12-01 00:00:00 UTC'), 'end' => (int) strtotime('2026-12-31 23:59:59 UTC'), 'included' => '3.00'];
                }

                return parent::openMonthFrom($userId, $from);
            }
        };
        $periods->staleMonth = $withItsOpenRow;

        return $periods;
    }

    /** The period repository of a request whose write is lost and that nobody else wrote for. */
    private function periodsThatLoseEveryWrite(): CreditPeriodRepository
    {
        return new class(static::getContainer()->get(ManagerRegistry::class)) extends CreditPeriodRepository {
            public function open(int $userId, int $periodStart, int $periodEnd, string $included, int $at): bool
            {
                return false;
            }

            public function close(int $userId, int $periodStart, string $charged, string $creditUsed): bool
            {
                return false;
            }

            public function addClosed(int $userId, int $periodStart, int $periodEnd, string $included, string $charged, string $creditUsed, int $at): bool
            {
                return false;
            }
        };
    }

    /**
     * The real period repository, counting the writes that keep an open month.
     *
     * @return CreditPeriodRepository&object{writes: array{open: int, follow: int}}
     */
    private function periodsThatCountWrites(): CreditPeriodRepository
    {
        return new class(static::getContainer()->get(ManagerRegistry::class)) extends CreditPeriodRepository {
            /** @var array{open: int, follow: int} */
            public array $writes = ['open' => 0, 'follow' => 0];

            public function open(int $userId, int $periodStart, int $periodEnd, string $included, int $at): bool
            {
                ++$this->writes['open'];

                return parent::open($userId, $periodStart, $periodEnd, $included, $at);
            }

            public function follow(int $userId, int $periodStart, string $included): void
            {
                ++$this->writes['follow'];
                parent::follow($userId, $periodStart, $included);
            }
        };
    }

    /**
     * The months of the test account that are closed, oldest first.
     *
     * @return list<array<string, string>>
     */
    private function closedRows(): array
    {
        return array_values(array_filter($this->allRows(), static fn (array $row): bool => '' !== $row['BCREDIT_USED']));
    }

    /**
     * The months of the test account that are still open, oldest first.
     *
     * @return list<array<string, string>>
     */
    private function openRows(): array
    {
        return array_values(array_filter($this->allRows(), static fn (array $row): bool => '' === $row['BCREDIT_USED']));
    }

    /**
     * The first and the last day of each month in $rows.
     *
     * @param list<array<string, string>> $rows
     *
     * @return array<string, string>
     */
    private function spans(array $rows): array
    {
        $spans = [];
        foreach ($rows as $row) {
            $spans[gmdate('Y-m-d', (int) $row['BPERIOD_START'])] = gmdate('Y-m-d', (int) $row['BPERIOD_END']);
        }

        return $spans;
    }

    /**
     * Every month row of the test account; a figure that is NULL reads as ''.
     *
     * @return list<array<string, string>>
     */
    private function allRows(): array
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
