<?php

declare(strict_types=1);

namespace App\Tests\Service\Seed;

use App\Seed\SubscriptionPlanSeeder;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The plan seeder against the test database, inside a transaction that is
 * rolled back.
 *
 * What it must do: insert the row of a level it sells when that row is
 * missing, and nothing else. It runs at every start of the backend, so
 * anything it wrote into an existing row would undo an operator's setting at
 * the next deploy. A budget of 0 means "no limit" and has to stay 0.
 */
final class SubscriptionPlanSeederTest extends KernelTestCase
{
    private Connection $connection;
    private SubscriptionPlanSeeder $seeder;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->seeder = self::getContainer()->get(SubscriptionPlanSeeder::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM BSUBSCRIPTIONS');
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAnEmptyTableGetsTheSeatsAndTheTwoOlderPlansAndNoLegacyPro(): void
    {
        $result = $this->seeder->seed();

        self::assertSame(5, $result->inserted);
        self::assertSame(0, $result->updated);
        self::assertSame(
            [
                'EDU' => ['EDU', '10.00', '0.00', '3.00', '36.00', 1, 'EUR'],
                'CORE' => ['CORE', '30.00', '0.00', '10.00', '120.00', 1, 'EUR'],
                'PRO' => ['PRO', '50.00', '0.00', '20.00', '240.00', 1, 'EUR'],
                'TEAM' => ['Team', '49.95', '499.50', '30.00', '360.00', 1, 'EUR'],
                'BUSINESS' => ['Business', '99.95', '999.50', '60.00', '720.00', 1, 'EUR'],
            ],
            $this->plans(),
        );
    }

    public function testASecondRunInsertsNothing(): void
    {
        $this->seeder->seed();
        $rows = $this->rows();

        $result = $this->seeder->seed();

        self::assertSame(0, $result->inserted);
        self::assertSame(0, $result->updated);
        self::assertSame(5, $result->skipped);
        self::assertSame($rows, $this->rows());
    }

    /**
     * The table of an install that was migrated: the legacy plan and all
     * five the seeder knows. Nothing is added and no row is written to.
     */
    public function testATableThatHoldsLegacyProGetsNothing(): void
    {
        $this->insertPlan('Legacy Pro', 'LPRO', '19.95', '10.00', '120.00');
        $this->insertPlan('EDU', 'EDU', '12.00', '4.00', '48.00');
        $this->insertPlan('CORE', 'CORE', '30.00', '10.00', '120.00');
        $this->insertPlan('PRO', 'PRO', '50.00', '20.00', '240.00');
        $this->insertPlan('Team', 'TEAM', '49.95', '30.00', '360.00');
        $this->insertPlan('Business', 'BUSINESS', '99.95', '60.00', '720.00');
        $rows = $this->rows();

        $result = $this->seeder->seed();

        self::assertSame(0, $result->inserted);
        self::assertSame(0, $result->updated);
        self::assertSame($rows, $this->rows());
    }

    /**
     * Zero means no limit. The seeder used to write the default budget into
     * such a row at every start.
     */
    public function testABudgetOfZeroStaysZero(): void
    {
        $this->insertPlan('Legacy Pro', 'LPRO', '19.95', '0.00', '0.00');
        $this->insertPlan('PRO', 'PRO', '50.00', '0.00', '0.00');
        $this->insertPlan('Team', 'TEAM', '49.95', '0.00', '360.00');
        $this->insertPlan('Business', 'BUSINESS', '99.95', '2500.00', '0.00');

        $result = $this->seeder->seed();

        self::assertSame(0, $result->updated);
        $plans = $this->plans();
        self::assertSame(['0.00', '0.00'], [$plans['LPRO'][3], $plans['LPRO'][4]]);
        self::assertSame(['0.00', '0.00'], [$plans['PRO'][3], $plans['PRO'][4]]);
        self::assertSame(['0.00', '360.00'], [$plans['TEAM'][3], $plans['TEAM'][4]], 'A yearly budget is not completed either');
        self::assertSame(['2500.00', '0.00'], [$plans['BUSINESS'][3], $plans['BUSINESS'][4]]);
    }

    public function testAnExistingRowKeepsItsPriceNameAndState(): void
    {
        $this->insertPlan('Starter', 'EDU', '12.00', '4.00', '48.00', 0);

        $result = $this->seeder->seed();

        self::assertSame(4, $result->inserted, 'The four other levels were missing');
        self::assertSame(['Starter', '12.00', '0.00', '4.00', '48.00', 0, 'EUR'], $this->plans()['EDU']);
    }

    private function insertPlan(string $name, string $level, string $price, string $budget, string $budgetYearly, int $active = 1): void
    {
        $this->connection->insert('BSUBSCRIPTIONS', [
            'BNAME' => $name,
            'BLEVEL' => $level,
            'BPRICE_MONTHLY' => $price,
            'BPRICE_YEARLY' => '0.00',
            'BCURRENCY' => 'EUR',
            'BDESCRIPTION' => $name.' plan',
            'BACTIVE' => $active,
            'BCOST_BUDGET_MONTHLY' => $budget,
            'BCOST_BUDGET_YEARLY' => $budgetYearly,
        ]);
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
        foreach ($this->rows() as $row) {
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
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM BSUBSCRIPTIONS ORDER BY BID');
    }
}
