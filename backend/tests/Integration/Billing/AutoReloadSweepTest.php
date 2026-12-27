<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Repository\SubscriptionRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\Reload\AutoReload;
use App\Service\Billing\Reload\AutoReloadSweep;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Tests\Support\ReloadScene;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

/**
 * The scheduler asks for the automatic reload of every account that
 * switched it on: `app:reloads:sweep` on the real tables, with the payment
 * provider of the test environment, which calls nobody.
 *
 * A usage row asks for the check of its own account on a queue. The sweep
 * is the way that needs no queue worker: it has to reach the account that
 * is due, leave every other account alone, and cost nothing while the
 * operator's switch is off.
 */
final class AutoReloadSweepTest extends KernelTestCase
{
    use ReloadScene;

    private const RUNNING = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_sweep', 'status' => 'active', 'plan' => 'EDU'];

    private const AGREED = ['amount_eur' => 20, 'auto' => true, 'consent_at' => 1798300800, 'consent_source' => 'plan_page', 'consent_subscription_id' => 'sub_test_sweep'];

    /** The stored settings this test changes, as [group, setting]. */
    private const SETTINGS = [
        'switch' => [BillingSetting::GROUP, 'AUTO_RELOAD'],
        'gate' => [PremiumFeatureGate::CONFIG_GROUP, PremiumFeatureGate::CONFIG_KEY],
        'markup' => [BillingSetting::GROUP, 'MARKUP_PERCENT'],
        'most' => [BillingSetting::GROUP, 'RELOAD_MAX_PER_PERIOD'],
    ];

    private Connection $connection;
    private FakeReloadChargeGateway $gateway;

    /** @var array<string, string|null> what was stored before the test */
    private array $before = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->gateway = new FakeReloadChargeGateway();
        static::getContainer()->set(ReloadChargeGateway::class, $this->gateway);

        foreach (self::SETTINGS as $name => [$group, $setting]) {
            $stored = $this->connection->fetchOne('SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [$group, $setting]);
            $this->before[$name] = false === $stored ? null : (string) $stored;
        }
        $this->store('switch', 'true');
        $this->store('gate', 'true');
        $this->store('markup', '0');
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            $this->store($name, $value);
        }
        foreach ($this->reloadAccounts as $id) {
            $this->connection->executeStatement('DELETE FROM BUSELOG WHERE BUSERID = ?', [$id]);
        }
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    public function testTheSweepReloadsTheAccountThatIsDueAndNoOther(): void
    {
        $due = $this->account('cus_test_sweep_due', self::AGREED, '1.00');
        $full = $this->account('cus_test_sweep_full', self::AGREED, '2.50');
        $off = $this->account('cus_test_sweep_off', ['amount_eur' => 20, 'auto' => false], '0.00');

        $tester = $this->sweep();

        self::assertSame(0, $tester->getStatusCode());
        $rows = $this->reloadRows($due);
        self::assertCount(1, $rows, 'no usage row and no queue asked for this reload');
        self::assertSame(['paid', 'auto', '20.00'], [$rows[0]['BSTATUS'], $rows[0]['BTRIGGER'], $rows[0]['BAMOUNT']]);
        self::assertSame([], $this->reloadRows($full), 'a budget above the line is left alone');
        self::assertSame([], $this->reloadRows($off), 'and so is an account that did not agree');
        self::assertMatchesRegularExpression('/Checked \d+ account\(s\) with the automatic reload on; started [1-9]\d* reload\(s\)\./', $tester->getDisplay());

        // The next minute finds nothing to do for it: the reload is in its budget.
        $this->sweep();
        self::assertCount(1, $this->reloadRows($due));
    }

    public function testWithTheSwitchOffTheSweepReadsNoAccountAndChargesNothing(): void
    {
        $due = $this->account('cus_test_sweep_switch', self::AGREED, '1.00');
        $this->store('switch', 'false');

        $tester = $this->sweep();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Automatic reloads are off on this install', $tester->getDisplay());
        self::assertSame([], $this->reloadRows($due));
        self::assertSame([], $this->gateway->calls);
    }

    public function testAMonthThatAllowsNoAutomaticReloadCountsAsTheSwitchOff(): void
    {
        $due = $this->account('cus_test_sweep_none', self::AGREED, '1.00');
        $this->store('most', '0');

        $tester = $this->sweep();

        self::assertStringContainsString('Automatic reloads are off on this install', $tester->getDisplay());
        self::assertSame([], $this->reloadRows($due));
        self::assertSame([], $this->gateway->calls);
    }

    public function testARunTheSchedulerAskedToStopStartsNoCheck(): void
    {
        $due = $this->account('cus_test_sweep_stop', self::AGREED, '1.00');
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $command = (new Application(self::$kernel))->find('app:reloads:sweep');
        // The application runs the command itself, not the stand-in it lists it by.
        if ($command instanceof LazyCommand) {
            $command = $command->getCommand();
        }
        if (\defined('SIGTERM')) {
            self::assertContains(\SIGTERM, $command->getSubscribedSignals(), 'the scheduler ends a job with this signal');
        }

        // The signal number of SIGTERM. The process stays alive, so a charge in flight gets its answer.
        self::assertFalse($command->handleSignal(15));
        $tester = new CommandTester($command);
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Stopped before the last account.', $tester->getDisplay());
        self::assertSame([], $this->reloadRows($due), 'no charge starts after the scheduler asked the run to stop');
        self::assertSame([], $this->gateway->calls);
    }

    public function testAnAccountWhoseCheckRunsElsewhereIsLeftToThatCheck(): void
    {
        $due = $this->account('cus_test_sweep_busy', self::AGREED, '1.00');
        $lock = static::getContainer()->get(LockFactory::class)->createLock(AutoReload::LOCK_PREFIX.$due->getId(), AutoReload::LOCK_SECONDS);
        self::assertTrue($lock->acquire());

        try {
            self::assertFalse(static::getContainer()->get(AutoReloadSweep::class)->check((int) $due->getId()));
        } finally {
            $lock->release();
        }

        self::assertSame([], $this->reloadRows($due), 'two checks of one account never charge at once');
    }

    public function testTheAccountsOfTheSweepAreTheOnesThatSwitchedItOnInIdOrder(): void
    {
        $first = $this->account('cus_test_sweep_first', self::AGREED, '2.50');
        $off = $this->account('cus_test_sweep_never', ['amount_eur' => 20, 'auto' => false], '2.50');
        $text = $this->account('cus_test_sweep_text', ['amount_eur' => 20, 'auto' => 'true'], '2.50');
        $second = $this->account('cus_test_sweep_second', self::AGREED, '2.50');
        $users = static::getContainer()->get(UserRepository::class);

        $ids = $users->idsWithAutoReloadOnAfter((int) $first->getId() - 1, 500);

        self::assertContains((int) $first->getId(), $ids);
        self::assertContains((int) $second->getId(), $ids);
        self::assertNotContains((int) $off->getId(), $ids);
        self::assertNotContains((int) $text->getId(), $ids, 'the text "true" is no switch that is on');
        $sorted = $ids;
        sort($sorted);
        self::assertSame($sorted, $ids);
        self::assertSame([(int) $first->getId()], $users->idsWithAutoReloadOnAfter((int) $first->getId() - 1, 1), 'a page holds as many as it was asked for');
        self::assertNotContains((int) $first->getId(), $users->idsWithAutoReloadOnAfter((int) $first->getId(), 500), 'and the next page starts after it');
    }

    /**
     * An EDU account with a running Stripe subscription, the stored reload
     * choice $reload, and exactly $left euros of its included budget left.
     *
     * @param array<string, mixed> $reload
     */
    private function account(string $customerId, array $reload, string $left): User
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => $customerId, 'subscription' => self::RUNNING, 'reload' => $reload]);
        $plan = static::getContainer()->get(SubscriptionRepository::class)->findOneBy(['level' => 'EDU']);
        self::assertNotNull($plan);
        $included = (float) $plan->getCostBudgetMonthly();
        self::assertGreaterThan(2.51, $included, 'the EDU plan of the test database has a budget');
        $this->connection->executeStatement(
            "INSERT INTO BUSELOG (BUSERID, BUNIXTIMES, BACTION, BPROVIDER, BMODEL, BTOKENS, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BESTIMATED, BCOST, BLATENCY, BSTATUS, BERROR, BMETADATA)
             VALUES (?, ?, 'MESSAGES', 'test', 'test-model', 10, 5, 5, 0, 0, 0, ?, 1, 'success', '', '{}')",
            [(int) $user->getId(), time(), number_format($included - (float) $left, 2, '.', '')],
        );

        return $user;
    }

    private function sweep(): CommandTester
    {
        // The scheduler starts the command in a process of its own: nothing is loaded yet.
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:reloads:sweep'));
        $tester->execute([]);

        return $tester;
    }

    /** Writes one stored setting past the entity manager. Null removes the row. */
    private function store(string $name, ?string $value): void
    {
        [$group, $setting] = self::SETTINGS[$name];
        $this->connection->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [$group, $setting]);
        if (null !== $value) {
            $this->connection->executeStatement('INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, ?, ?, ?)', [$group, $setting, $value]);
        }
        static::getContainer()->get(EntityManagerInterface::class)->clear();
    }
}
