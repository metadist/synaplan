<?php

declare(strict_types=1);

namespace App\Seed;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Adds the plan rows a new install sells: the seats EDU, CORE and PRO, and
 * the two older plans TEAM and BUSINESS.
 *
 * A row is inserted only when its level has none. A row that exists is
 * never written to: name, price, state and budget belong to the operator
 * after the first seed. This seeder runs at every start of the backend, so
 * a default written into an existing row would undo a setting at the next
 * deploy. A budget of 0 means "no limit" and stays 0.
 *
 * Legacy Pro (LPRO) is never created here. Its row is the Pro row of an
 * install from before the seats, renamed by the migration that added them.
 */
#[AsTaggedItem(priority: 300)]
final readonly class SubscriptionPlanSeeder implements SeederInterface
{
    /**
     * The reference rows, lowest level first. The seat rows hold the same
     * values as the migration that added the seats to an existing install.
     *
     * @var array<string, array{
     *     name: string,
     *     priceMonthly: string,
     *     priceYearly: string,
     *     description: string,
     *     costBudgetMonthly: string,
     *     costBudgetYearly: string
     * }>
     */
    private const PLAN_DEFAULTS = [
        'EDU' => [
            'name' => 'EDU',
            'priceMonthly' => '10.00',
            'priceYearly' => '0.00',
            'description' => 'One seat for learning and teaching',
            'costBudgetMonthly' => '3.00',
            'costBudgetYearly' => '36.00',
        ],
        'CORE' => [
            'name' => 'CORE',
            'priceMonthly' => '30.00',
            'priceYearly' => '0.00',
            'description' => 'One seat for everyday work',
            'costBudgetMonthly' => '10.00',
            'costBudgetYearly' => '120.00',
        ],
        'PRO' => [
            'name' => 'PRO',
            'priceMonthly' => '50.00',
            'priceYearly' => '0.00',
            'description' => 'One seat for heavy use',
            'costBudgetMonthly' => '20.00',
            'costBudgetYearly' => '240.00',
        ],
        'TEAM' => [
            'name' => 'Team',
            'priceMonthly' => '49.95',
            'priceYearly' => '499.50',
            'description' => 'Team plan with collaboration features',
            'costBudgetMonthly' => '30.00',
            'costBudgetYearly' => '360.00',
        ],
        'BUSINESS' => [
            'name' => 'Business',
            'priceMonthly' => '99.95',
            'priceYearly' => '999.50',
            'description' => 'Business plan with unlimited usage',
            'costBudgetMonthly' => '60.00',
            'costBudgetYearly' => '720.00',
        ],
    ];

    public function __construct(private Connection $connection)
    {
    }

    public function label(): string
    {
        return 'subscriptions';
    }

    public function description(): string
    {
        return 'BSUBSCRIPTIONS — plan rows of a new install';
    }

    /**
     * Inserts the row of each level that has none and leaves every other row as it is.
     */
    public function seed(): SeedResult
    {
        $inserted = 0;
        $skipped = 0;

        // One level at a time: an existing row is counted as skipped and never read further.
        foreach (self::PLAN_DEFAULTS as $level => $defaults) {
            $exists = $this->connection->fetchOne('SELECT 1 FROM BSUBSCRIPTIONS WHERE BLEVEL = :level LIMIT 1', ['level' => $level]);
            if (false !== $exists) {
                ++$skipped;
                continue;
            }

            $this->connection->executeStatement(
                'INSERT INTO BSUBSCRIPTIONS
                    (BNAME, BLEVEL, BPRICE_MONTHLY, BPRICE_YEARLY, BCURRENCY, BDESCRIPTION, BACTIVE,
                     BCOST_BUDGET_MONTHLY, BCOST_BUDGET_YEARLY)
                 VALUES
                    (:name, :level, :price_monthly, :price_yearly, :currency, :description, 1,
                     :budget_monthly, :budget_yearly)',
                [
                    'name' => $defaults['name'],
                    'level' => $level,
                    'price_monthly' => $defaults['priceMonthly'],
                    'price_yearly' => $defaults['priceYearly'],
                    'currency' => 'EUR',
                    'description' => $defaults['description'],
                    'budget_monthly' => $defaults['costBudgetMonthly'],
                    'budget_yearly' => $defaults['costBudgetYearly'],
                ]
            );
            ++$inserted;
        }

        return new SeedResult(
            label: 'subscriptions',
            inserted: $inserted,
            updated: 0,
            skipped: $skipped,
            preserved: 0,
        );
    }
}
