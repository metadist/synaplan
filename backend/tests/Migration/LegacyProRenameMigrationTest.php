<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Repository\UserRepository;
use App\Seed\RateLimitConfigSeeder;
use App\Seed\SubscriptionPlanSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261211150000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the Legacy Pro rename against the test database, inside a transaction
 * that is rolled back.
 *
 * Each test starts from an install as it was before the seats: a Pro plan at
 * 19.95 with a budget of 10, Pro accounts from Stripe, from an app store and
 * from a sign-up code, an unused Pro code, a customized Pro limit, and
 * history rows that name Pro. After the migration every one of them reads
 * LPRO, the rows of EDU, CORE and the new PRO exist, and the history is as it
 * was. A second run changes nothing, so an account that buys the new PRO is
 * never renamed. The rename looks for the LPRO row and for nothing else, so
 * it also runs when the seeder of this release came first.
 */
final class LegacyProRenameMigrationTest extends KernelTestCase
{
    private const CUSTOM_HOURLY_LIMIT = '777';

    /** The limit of Pro that no code reads. Neither the migration nor the seeder copies it. */
    private const UNREAD_LIMIT = 'FILE_UPLOADS_MONTHLY';

    /** A limit an operator can store for Pro that the seeder has no default for. */
    private const LIMIT_WITHOUT_A_DEFAULT = 'IMAGES_HOURLY';

    /** The limit groups that start from the limits of Pro. */
    private const NEW_GROUPS = ['RATELIMITS_LPRO', 'RATELIMITS_EDU', 'RATELIMITS_CORE'];

    /** The ids the next Stripe event and the next store notification look the Pro subscribers up by. */
    private const STRIPE_CUSTOMER = 'cus_test_legacy_pro_rename';
    private const STORE_PURCHASE = 'tx_test_legacy_pro_rename';

    private Connection $connection;

    private int $stripeUser;
    private int $storeUser;
    private int $codeUser;
    private int $teamUser;
    private int $signupCode;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->givenAnInstallFromBeforeTheSeats();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testEveryProAccountReadsLegacyProWithTheSameId(): void
    {
        $this->runMigration();

        self::assertSame('LPRO', $this->levelOf($this->stripeUser));
        self::assertSame('LPRO', $this->levelOf($this->storeUser));
        self::assertSame('LPRO', $this->levelOf($this->codeUser));
        self::assertSame('TEAM', $this->levelOf($this->teamUser), 'Another level is left alone');
        self::assertSame(
            [
                $this->stripeUser => ['stripe' => 'LPRO'],
                $this->storeUser => ['iap' => 'LPRO'],
                $this->codeUser => ['code' => 'LPRO'],
                $this->teamUser => ['admin' => 'TEAM'],
            ],
            $this->grants(),
        );
    }

    public function testTheSubscriptionRecordNamesLegacyProAndKeepsEverythingElse(): void
    {
        $before = $this->paymentDetails($this->stripeUser);

        $this->runMigration();

        $after = $this->paymentDetails($this->stripeUser);
        self::assertSame('LPRO', $after['subscription']['plan']);
        $before['subscription']['plan'] = 'LPRO';
        self::assertSame($before, $after, 'Only the plan of the record changed');
        self::assertSame('LPRO', $this->paymentDetails($this->storeUser)['subscription']['plan']);
        self::assertSame([], $this->paymentDetails($this->codeUser), 'An account without a subscription record keeps none');
        self::assertSame('TEAM', $this->paymentDetails($this->teamUser)['subscription']['plan']);
    }

    /**
     * The lookups search the text of the column for the compact
     * `"key":"value"` the entity manager writes, so the rename leaves the
     * record in that form.
     */
    public function testAMigratedSubscriberIsStillFoundByItsStripeCustomerAndItsStorePurchase(): void
    {
        $this->runMigration();

        $users = self::getContainer()->get(UserRepository::class);
        self::assertSame($this->stripeUser, $users->findByStripeCustomerId(self::STRIPE_CUSTOMER)?->getId(), 'the next Stripe event must find the account');
        self::assertSame($this->storeUser, $users->findByIapPurchaseId(self::STORE_PURCHASE)?->getId(), 'the next store notification must find the account');
    }

    public function testAnUnusedProCodeKeepsItsPromise(): void
    {
        $this->runMigration();

        self::assertSame('LPRO', $this->connection->fetchOne('SELECT BLEVEL FROM BSIGNUP_CODES WHERE BID = ?', [$this->signupCode]));
    }

    public function testTheProPlanBecomesLegacyProAndTheSeatRowsExist(): void
    {
        $this->runMigration();

        self::assertSame(
            [
                // The row that was Pro keeps its place, its price, its budgets and its state.
                'LPRO' => ['Legacy Pro', '19.95', '199.50', '10.00', '120.00', 1, 'EUR'],
                'TEAM' => ['Team', '49.95', '499.50', '0.00', '0.00', 1, 'EUR'],
                'BUSINESS' => ['Business', '99.95', '999.50', '2500.00', '30000.00', 0, 'EUR'],
                'EDU' => ['EDU', '10.00', '0.00', '3.00', '36.00', 1, 'EUR'],
                'CORE' => ['CORE', '30.00', '0.00', '10.00', '120.00', 1, 'EUR'],
                'PRO' => ['PRO', '50.00', '0.00', '20.00', '240.00', 1, 'EUR'],
            ],
            $this->plans(),
        );
    }

    /**
     * BUSINESS holds a budget an operator set, TEAM a budget of 0, which
     * means no limit. Neither the migration nor the seeder that runs after
     * it at every start may write a default over them.
     */
    public function testNoBudgetOfAnExistingPlanChanges(): void
    {
        $this->runMigration();
        self::getContainer()->get(SubscriptionPlanSeeder::class)->seed();

        $plans = $this->plans();
        self::assertSame(['2500.00', '30000.00'], [$plans['BUSINESS'][3], $plans['BUSINESS'][4]]);
        self::assertSame(['0.00', '0.00'], [$plans['TEAM'][3], $plans['TEAM'][4]]);
        self::assertSame(['10.00', '120.00'], [$plans['LPRO'][3], $plans['LPRO'][4]]);
        self::assertCount(6, $plans, 'The seeder adds no row to a migrated install');
    }

    /**
     * Every limit of Pro reaches the three new groups but the one no code
     * reads: an upload counts against FILE_ANALYSIS, so a FILE_UPLOADS limit
     * limits nothing and a new group does not start with it.
     */
    public function testTheProLimitsAreCopiedToTheNewGroupsWhereTheyAreMissing(): void
    {
        $pro = $this->limits('RATELIMITS_PRO');
        self::assertSame(self::CUSTOM_HOURLY_LIMIT, $pro['MESSAGES_HOURLY']);
        self::assertArrayHasKey(self::UNREAD_LIMIT, $pro, 'The fixture holds the limit that is not copied');
        $copied = array_diff_key($pro, [self::UNREAD_LIMIT => true]);

        $this->runMigration();

        self::assertSame($pro, $this->limits('RATELIMITS_PRO'), 'The group of the new PRO keeps its rows');
        self::assertSame($copied, $this->limits('RATELIMITS_LPRO'));
        self::assertSame($copied, $this->limits('RATELIMITS_CORE'));
        self::assertSame(
            array_replace($copied, ['MESSAGES_HOURLY' => '5']),
            $this->limits('RATELIMITS_EDU'),
            'A value that is already stored for a new group is kept',
        );
    }

    /**
     * The seeder runs after the migration at every start. It copies the
     * defaults of PRO to a group it finds empty, and it leaves the same
     * limit out.
     */
    public function testNeitherTheMigrationNorTheSeederWritesTheLimitNoCodeReads(): void
    {
        $seeder = self::getContainer()->get(RateLimitConfigSeeder::class);

        $this->runMigration();
        $seeder->seed();

        foreach (self::NEW_GROUPS as $group) {
            self::assertArrayNotHasKey(self::UNREAD_LIMIT, $this->limits($group), $group.' after the migration and the seeder');
        }

        // The seeder alone, as on an install that starts with this release.
        $this->connection->executeStatement("DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP IN ('RATELIMITS_LPRO', 'RATELIMITS_EDU', 'RATELIMITS_CORE')");
        $seeder->seed();

        foreach (self::NEW_GROUPS as $group) {
            $limits = $this->limits($group);
            self::assertArrayNotHasKey(self::UNREAD_LIMIT, $limits, $group.' from the seeder alone');
            self::assertSame('5000', $limits['MESSAGES_MONTHLY'], $group.' starts from the defaults of PRO');
        }
    }

    public function testHistoryIsNotTouched(): void
    {
        $before = $this->history();

        $this->runMigration();

        self::assertSame($before, $this->history());
        self::assertSame('PRO', $before['code uses'][0]['BLEVEL']);
        self::assertStringContainsString('"new_level":"PRO"', (string) $before['audit'][0]['BSUBJECT']);
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->runMigration();
        $first = $this->state();

        $this->runMigration();

        self::assertSame($first, $this->state());
    }

    /**
     * After the migration PRO is the new seat. An account that buys it, a
     * code that carries it and a customized limit of it must survive a
     * second run as they are.
     */
    public function testAnAccountOnTheNewProIsNeverRenamed(): void
    {
        $this->runMigration();
        $buyer = $this->insertUser('PRO', ['subscription' => ['source' => 'stripe', 'plan' => 'PRO', 'status' => 'active', 'stripe_subscription_id' => 'sub_test_new_pro']]);
        $this->insertGrant($buyer, 'stripe', 'PRO', 'sub_test_new_pro');
        $code = $this->insertSignupCode('PRO');

        $this->runMigration();

        self::assertSame('PRO', $this->levelOf($buyer));
        self::assertSame('PRO', $this->paymentDetails($buyer)['subscription']['plan']);
        self::assertSame(['stripe' => 'PRO'], $this->grants()[$buyer]);
        self::assertSame('PRO', $this->connection->fetchOne('SELECT BLEVEL FROM BSIGNUP_CODES WHERE BID = ?', [$code]));
        self::assertSame('50.00', $this->plans()['PRO'][1]);
    }

    /**
     * An install without a Pro plan row: its Pro accounts are renamed like
     * any other, and no LPRO row is made up for them. A level without a row
     * has no limit, and a row written here would guess a price and a
     * budget. So no row marks the rename as done on such an install; there
     * Doctrine's version row alone keeps it from running twice.
     */
    public function testAnInstallWithoutAProPlanRowGetsNoLegacyProRow(): void
    {
        $this->connection->executeStatement("DELETE FROM BSUBSCRIPTIONS WHERE BLEVEL = 'PRO'");

        $this->runMigration();

        self::assertSame('LPRO', $this->levelOf($this->stripeUser));
        self::assertSame('LPRO', $this->levelOf($this->codeUser));
        self::assertSame(['stripe' => 'LPRO'], $this->grants()[$this->stripeUser]);
        self::assertSame('LPRO', $this->connection->fetchOne('SELECT BLEVEL FROM BSIGNUP_CODES WHERE BID = ?', [$this->signupCode]));
        self::assertSame(['TEAM', 'BUSINESS', 'EDU', 'CORE', 'PRO'], array_keys($this->plans()));
        self::assertSame('50.00', $this->plans()['PRO'][1], 'The PRO row is the one of the new seat');
    }

    /**
     * The start of a container runs the migration before the seeders. A
     * seed by hand on an updated checkout can come first. The seeder of
     * this release adds the rows of EDU and CORE next to the old Pro row
     * and fills the three new limit groups. The rename still has to run:
     * it looks for the LPRO row, which only it writes.
     *
     * What the limit groups hold in this order: the seeder wrote the
     * defaults of PRO first, and the migration never overwrites a stored
     * value. So a Pro limit an operator changed does not reach the new
     * groups for a setting the seeder knows. It does for a setting the
     * seeder has no default for.
     */
    public function testTheRenameStillRunsWhenTheSeederOfThisReleaseCameFirst(): void
    {
        $this->connection->insert('BCONFIG', ['BOWNERID' => 0, 'BGROUP' => 'RATELIMITS_PRO', 'BSETTING' => self::LIMIT_WITHOUT_A_DEFAULT, 'BVALUE' => '7']);

        self::getContainer()->get(SubscriptionPlanSeeder::class)->seed();
        self::getContainer()->get(RateLimitConfigSeeder::class)->seed();
        self::assertSame(['PRO', 'TEAM', 'BUSINESS', 'EDU', 'CORE'], array_keys($this->plans()), 'The seeder added EDU and CORE and no LPRO');

        $this->runMigration();

        self::assertSame('LPRO', $this->levelOf($this->stripeUser));
        self::assertSame('LPRO', $this->levelOf($this->storeUser));
        self::assertSame('LPRO', $this->levelOf($this->codeUser));
        self::assertSame(
            [
                $this->stripeUser => ['stripe' => 'LPRO'],
                $this->storeUser => ['iap' => 'LPRO'],
                $this->codeUser => ['code' => 'LPRO'],
                $this->teamUser => ['admin' => 'TEAM'],
            ],
            $this->grants(),
        );
        self::assertSame('LPRO', $this->paymentDetails($this->stripeUser)['subscription']['plan']);
        self::assertSame('LPRO', $this->connection->fetchOne('SELECT BLEVEL FROM BSIGNUP_CODES WHERE BID = ?', [$this->signupCode]));
        self::assertSame(
            [
                // The row that was Pro, with its price and its budget.
                'LPRO' => ['Legacy Pro', '19.95', '199.50', '10.00', '120.00', 1, 'EUR'],
                'TEAM' => ['Team', '49.95', '499.50', '0.00', '0.00', 1, 'EUR'],
                'BUSINESS' => ['Business', '99.95', '999.50', '2500.00', '30000.00', 0, 'EUR'],
                'EDU' => ['EDU', '10.00', '0.00', '3.00', '36.00', 1, 'EUR'],
                'CORE' => ['CORE', '30.00', '0.00', '10.00', '120.00', 1, 'EUR'],
                // The new seat, added by the migration after the rename freed the code.
                'PRO' => ['PRO', '50.00', '0.00', '20.00', '240.00', 1, 'EUR'],
            ],
            $this->plans(),
        );

        self::assertSame(self::CUSTOM_HOURLY_LIMIT, $this->limits('RATELIMITS_PRO')['MESSAGES_HOURLY']);
        foreach (self::NEW_GROUPS as $group) {
            $limits = $this->limits($group);
            self::assertSame('7', $limits[self::LIMIT_WITHOUT_A_DEFAULT], $group.': the operator\'s value arrives where the seeder wrote none');
            self::assertArrayNotHasKey(self::UNREAD_LIMIT, $limits, $group);
        }
        self::assertSame('100', $this->limits('RATELIMITS_LPRO')['MESSAGES_HOURLY'], 'The default the seeder wrote first is kept');
        self::assertSame('100', $this->limits('RATELIMITS_CORE')['MESSAGES_HOURLY']);
        self::assertSame('5', $this->limits('RATELIMITS_EDU')['MESSAGES_HOURLY'], 'A value stored ahead of time is kept by both');
    }

    /**
     * A development or test stack empties the plan table after the
     * migrations and lets the seeder fill it. Both ways must give the same
     * seat rows.
     */
    public function testTheSeatRowsAreTheOnesTheSeederInserts(): void
    {
        $this->connection->executeStatement('DELETE FROM BSUBSCRIPTIONS');
        $this->runMigration();
        $migrated = $this->seatRows();

        $this->connection->executeStatement('DELETE FROM BSUBSCRIPTIONS');
        self::getContainer()->get(SubscriptionPlanSeeder::class)->seed();

        self::assertSame($migrated, $this->seatRows());
        self::assertArrayNotHasKey('LPRO', $this->plans(), 'The seeder never creates the legacy plan');
    }

    private function givenAnInstallFromBeforeTheSeats(): void
    {
        // The plan table as the seeder left it before the seats, with two budgets an operator changed.
        $this->connection->executeStatement('DELETE FROM BSUBSCRIPTIONS');
        $this->insertPlan('Pro', 'PRO', '19.95', '199.50', '10.00', '120.00', 1);
        $this->insertPlan('Team', 'TEAM', '49.95', '499.50', '0.00', '0.00', 1);
        $this->insertPlan('Business', 'BUSINESS', '99.95', '999.50', '2500.00', '30000.00', 0);

        $this->stripeUser = $this->insertUser('PRO', [
            'stripe_customer_id' => self::STRIPE_CUSTOMER,
            'subscription' => ['source' => 'stripe', 'plan' => 'PRO', 'status' => 'active', 'stripe_subscription_id' => 'sub_test_legacy', 'settled' => true],
        ]);
        $this->insertGrant($this->stripeUser, 'stripe', 'PRO', 'sub_test_legacy');
        $this->storeUser = $this->insertUser('PRO', ['subscription' => ['source' => 'apple', 'plan' => 'PRO', 'status' => 'active', 'product_id' => 'app.test.pro', 'original_transaction_id' => self::STORE_PURCHASE]]);
        $this->insertGrant($this->storeUser, 'iap', 'PRO', null);
        $this->codeUser = $this->insertUser('PRO', []);
        $this->insertGrant($this->codeUser, 'code', 'PRO', null);
        $this->teamUser = $this->insertUser('TEAM', ['subscription' => ['source' => 'stripe', 'plan' => 'TEAM', 'status' => 'active']]);
        $this->insertGrant($this->teamUser, 'admin', 'TEAM', null);

        $this->signupCode = $this->insertSignupCode('PRO');
        $this->connection->insert('BSIGNUP_CODE_USES', ['BCODEID' => $this->signupCode, 'BUSERID' => $this->codeUser, 'BLEVEL' => 'PRO', 'BUSEDAT' => 1765000000]);
        $this->connection->insert('BAUDITLOG', [
            'BACTORID' => 1,
            'BACTION' => 'admin.user_level_change',
            'BRESOURCEKIND' => 'user',
            'BRESOURCEID' => (string) $this->codeUser,
            'BSUBJECT' => '{"old_level":"NEW","new_level":"PRO"}',
            'BIP' => '127.0.0.1',
            'BCREATED' => 1765000000,
        ]);
        $this->connection->insert('BUSELOG', [
            'BUSERID' => $this->stripeUser,
            'BUNIXTIMES' => 1765000000,
            'BACTION' => 'MESSAGES',
            'BCOST' => '0.250000',
            'BERROR' => '',
            'BMETADATA' => '{"level":"PRO"}',
        ]);

        // Limits: no group for a new level yet, one Pro value an operator changed, one EDU value stored ahead of time.
        $this->connection->executeStatement("DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP IN ('RATELIMITS_LPRO', 'RATELIMITS_EDU', 'RATELIMITS_CORE')");
        $this->connection->executeStatement(
            "INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, 'RATELIMITS_PRO', 'MESSAGES_HOURLY', :value)
             ON DUPLICATE KEY UPDATE BVALUE = VALUES(BVALUE)",
            ['value' => self::CUSTOM_HOURLY_LIMIT],
        );
        $this->connection->insert('BCONFIG', ['BOWNERID' => 0, 'BGROUP' => 'RATELIMITS_EDU', 'BSETTING' => 'MESSAGES_HOURLY', 'BVALUE' => '5']);
        // Pro holds the upload limit that no code reads, as every install of before does.
        $this->connection->executeStatement(
            "INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, 'RATELIMITS_PRO', :setting, '200')
             ON DUPLICATE KEY UPDATE BVALUE = BVALUE",
            ['setting' => self::UNREAD_LIMIT],
        );
    }

    private function insertPlan(string $name, string $level, string $price, string $yearly, string $budget, string $budgetYearly, int $active): void
    {
        $this->connection->insert('BSUBSCRIPTIONS', [
            'BNAME' => $name,
            'BLEVEL' => $level,
            'BPRICE_MONTHLY' => $price,
            'BPRICE_YEARLY' => $yearly,
            'BCURRENCY' => 'EUR',
            'BDESCRIPTION' => $name.' plan',
            'BACTIVE' => $active,
            'BCOST_BUDGET_MONTHLY' => $budget,
            'BCOST_BUDGET_YEARLY' => $budgetYearly,
        ]);
    }

    /**
     * @param array<string, mixed> $paymentDetails
     */
    private function insertUser(string $level, array $paymentDetails): int
    {
        $this->connection->insert('BUSER', [
            'BCREATED' => '20261201120000',
            'BMAIL' => 'legacy-pro-'.bin2hex(random_bytes(6)).'@test.synaplan.com',
            'BPROVIDERID' => 'local',
            'BUSERLEVEL' => $level,
            'BUSERDETAILS' => '[]',
            'BPAYMENTDETAILS' => json_encode($paymentDetails, \JSON_THROW_ON_ERROR),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function insertGrant(int $userId, string $source, string $level, ?string $ref): void
    {
        $this->connection->insert('BUSER_LEVEL_GRANTS', ['BUSERID' => $userId, 'BSOURCE' => $source, 'BLEVEL' => $level, 'BREF' => $ref, 'BCREATED' => 1765000000]);
    }

    private function insertSignupCode(string $level): int
    {
        $this->connection->insert('BSIGNUP_CODES', [
            'BCODEHASH' => hash('sha256', random_bytes(16)),
            'BPREFIX' => 'TEST',
            'BLABEL' => 'Legacy Pro rename test',
            'BLEVEL' => $level,
            'BCREATEDBY' => 1,
            'BCREATED' => 1765000000,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function levelOf(int $userId): string
    {
        return (string) $this->connection->fetchOne('SELECT BUSERLEVEL FROM BUSER WHERE BID = ?', [$userId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentDetails(int $userId): array
    {
        return (array) json_decode((string) $this->connection->fetchOne('SELECT BPAYMENTDETAILS FROM BUSER WHERE BID = ?', [$userId]), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * The grants of every account this test created: user id, then source to level.
     *
     * @return array<int, array<string, string>>
     */
    private function grants(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT g.BUSERID, g.BSOURCE, g.BLEVEL FROM BUSER_LEVEL_GRANTS g JOIN BUSER u ON u.BID = g.BUSERID
             WHERE u.BMAIL LIKE 'legacy-pro-%@test.synaplan.com' ORDER BY g.BUSERID, g.BSOURCE",
        );
        $grants = [];
        foreach ($rows as $row) {
            $grants[(int) $row['BUSERID']][(string) $row['BSOURCE']] = (string) $row['BLEVEL'];
        }

        return $grants;
    }

    /**
     * Every plan row in the order it was written: level, then name, price a
     * month and a year, budget a month and a year, active, currency.
     *
     * @return array<string, array{string, string, string, string, string, int, string}>
     */
    private function plans(): array
    {
        $plans = [];
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM BSUBSCRIPTIONS ORDER BY BID') as $row) {
            self::assertArrayNotHasKey((string) $row['BLEVEL'], $plans, 'One row per level');
            $plans[(string) $row['BLEVEL']] = [
                (string) $row['BNAME'],
                (string) $row['BPRICE_MONTHLY'],
                (string) $row['BPRICE_YEARLY'],
                (string) $row['BCOST_BUDGET_MONTHLY'],
                (string) $row['BCOST_BUDGET_YEARLY'],
                (int) $row['BACTIVE'],
                (string) $row['BCURRENCY'],
            ];
        }

        return $plans;
    }

    /**
     * The rows of EDU, CORE and PRO without their ids, so two ways of creating them can be compared.
     *
     * @return list<array<string, mixed>>
     */
    private function seatRows(): array
    {
        $rows = $this->connection->fetchAllAssociative("SELECT * FROM BSUBSCRIPTIONS WHERE BLEVEL IN ('EDU', 'CORE', 'PRO') ORDER BY BPRICE_MONTHLY");
        self::assertCount(3, $rows);

        return array_map(static function (array $row): array {
            unset($row['BID']);

            return $row;
        }, $rows);
    }

    /**
     * @return array<string, string> setting to value
     */
    private function limits(string $group): array
    {
        /** @var array<string, string> $limits */
        $limits = $this->connection->fetchAllKeyValue('SELECT BSETTING, BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? ORDER BY BSETTING', [$group]);
        ksort($limits);

        return $limits;
    }

    /**
     * The three history tables the migration must leave alone.
     *
     * @return array{audit: list<array<string, mixed>>, 'code uses': list<array<string, mixed>>, usage: list<array<string, mixed>>}
     */
    private function history(): array
    {
        return [
            'audit' => $this->connection->fetchAllAssociative('SELECT * FROM BAUDITLOG WHERE BRESOURCEKIND = ? AND BRESOURCEID = ? ORDER BY BID', ['user', (string) $this->codeUser]),
            'code uses' => $this->connection->fetchAllAssociative('SELECT * FROM BSIGNUP_CODE_USES WHERE BCODEID = ? ORDER BY BID', [$this->signupCode]),
            'usage' => $this->connection->fetchAllAssociative('SELECT * FROM BUSELOG WHERE BUSERID = ? ORDER BY BID', [$this->stripeUser]),
        ];
    }

    /**
     * Everything the migration may write, read back in full.
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        return [
            'plans' => $this->connection->fetchAllAssociative('SELECT * FROM BSUBSCRIPTIONS ORDER BY BID'),
            'users' => $this->connection->fetchAllAssociative('SELECT BID, BUSERLEVEL, BPAYMENTDETAILS FROM BUSER ORDER BY BID'),
            'grants' => $this->connection->fetchAllAssociative('SELECT * FROM BUSER_LEVEL_GRANTS ORDER BY BID'),
            'codes' => $this->connection->fetchAllAssociative('SELECT BID, BLEVEL FROM BSIGNUP_CODES ORDER BY BID'),
            'limits' => $this->connection->fetchAllAssociative("SELECT * FROM BCONFIG WHERE BGROUP LIKE 'RATELIMITS\\_%' ORDER BY BID"),
        ];
    }

    private function runMigration(): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261211150000.php';

        $migration = new Version20261211150000($this->connection, new NullLogger());
        $migration->up(new Schema());
        $this->executeQueued($migration);
    }

    private function executeQueued(AbstractMigration $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }
}
