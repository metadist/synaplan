<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The seats EDU, CORE and PRO, and the Pro plan of before as Legacy Pro.
 *
 * The level code PRO now means the new PRO seat. Whoever holds the Pro plan
 * of before keeps it under the code LPRO: the account, its grants, its
 * subscription record, and a sign-up code that promised it. The plan row
 * that was Pro becomes LPRO, "Legacy Pro", and keeps its price, its budgets
 * and its state. Then the rows of EDU, CORE and PRO are added, and the
 * limits of Pro are copied to the groups a new level has no value in yet.
 *
 * The rename runs while the plan table has no LPRO row, and only then.
 * That row is the mark of this migration: nothing else writes it, not the
 * seeder either, which adds EDU and CORE on its own. So the rename still
 * runs when `app:seed` of this release came first. From the first run on,
 * an account on PRO has bought the new seat and stays on it. The plan row
 * is renamed last, so a run that stops halfway does the renames again.
 *
 * An install that had no Pro plan row gets no LPRO row: a missing row
 * means no limit, and any row written here would guess a price and a
 * budget. On such an install only Doctrine's version row keeps the rename
 * from running twice.
 *
 * Never written: the budget of a plan row that exists, and the history in
 * BAUDITLOG, BSIGNUP_CODE_USES and BUSELOG.
 *
 * Galera-safe: raw addSql only, no Schema API, no table or column change.
 */
final class Version20261211150000 extends AbstractMigration
{
    /**
     * The seat rows: level to name, price a month, budget a month, budget a
     * year, description. {@see \App\Seed\SubscriptionPlanSeeder} holds the
     * same values for an install that starts with an empty plan table.
     *
     * @var array<string, array{string, string, string, string, string}>
     */
    private const SEATS = [
        'EDU' => ['EDU', '10.00', '3.00', '36.00', 'One seat for learning and teaching'],
        'CORE' => ['CORE', '30.00', '10.00', '120.00', 'One seat for everyday work'],
        'PRO' => ['PRO', '50.00', '20.00', '240.00', 'One seat for heavy use'],
    ];

    /**
     * The limit groups that start from the limits of Pro.
     *
     * @var list<string>
     */
    private const GROUPS_FROM_PRO = ['RATELIMITS_LPRO', 'RATELIMITS_EDU', 'RATELIMITS_CORE'];

    /**
     * The one limit of Pro that is not copied. No code reads it: an upload
     * counts against FILE_ANALYSIS. A new group does not start with a limit
     * that limits nothing. The same setting as
     * {@see \App\Seed\RateLimitConfigSeeder::NOT_COPIED}, written out here
     * so a later change of the seeder cannot change what this migration did.
     */
    private const NOT_COPIED = 'FILE_UPLOADS_MONTHLY';

    public function getDescription(): string
    {
        return 'Rename the Pro plan to Legacy Pro (LPRO) and add the plan rows of EDU, CORE and PRO';
    }

    public function up(Schema $schema): void
    {
        if (!$this->renameIsDone()) {
            $this->renameProToLegacyPro();
        }

        // Each seat row is added only when its level has none, so a second run adds nothing.
        foreach (self::SEATS as $level => [$name, $price, $budget, $budgetYearly, $description]) {
            $this->addSql(
                "INSERT INTO BSUBSCRIPTIONS
                    (BNAME, BLEVEL, BPRICE_MONTHLY, BPRICE_YEARLY, BCURRENCY, BDESCRIPTION, BACTIVE,
                     BCOST_BUDGET_MONTHLY, BCOST_BUDGET_YEARLY)
                 SELECT :name, :level, :price, '0.00', 'EUR', :description, 1, :budget, :budget_yearly
                 FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM BSUBSCRIPTIONS WHERE BLEVEL = :level)",
                [
                    'name' => $name,
                    'level' => $level,
                    'price' => $price,
                    'description' => $description,
                    'budget' => $budget,
                    'budget_yearly' => $budgetYearly,
                ],
            );
        }

        // A value that is already stored for a new group is kept: INSERT IGNORE skips it.
        foreach (self::GROUPS_FROM_PRO as $group) {
            $this->addSql(
                "INSERT IGNORE INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE)
                 SELECT 0, :group, BSETTING, BVALUE FROM BCONFIG
                 WHERE BOWNERID = 0 AND BGROUP = 'RATELIMITS_PRO' AND BSETTING <> :not_copied",
                ['group' => $group, 'not_copied' => self::NOT_COPIED],
            );
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Once PRO is sold as the new seat, an account on
        // PRO can no longer be told from one that held the Pro plan of before,
        // so a rename back would move buyers of the new seat to the old plan.
    }

    /**
     * True once the plan table holds the row that only the rename writes.
     */
    private function renameIsDone(): bool
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM BSUBSCRIPTIONS WHERE BLEVEL = 'LPRO'") > 0;
    }

    /**
     * Moves everything that holds the Pro plan of before to LPRO. The plan
     * row comes last: it is the mark that ends the rename.
     */
    private function renameProToLegacyPro(): void
    {
        $this->addSql("UPDATE BUSER SET BUSERLEVEL = 'LPRO' WHERE BUSERLEVEL = 'PRO'");
        // JSON_SET writes a space after every colon. The lookups by Stripe customer and by store
        // purchase search the compact text the entity manager writes, so the record stays compact.
        $this->addSql(
            "UPDATE BUSER
             SET BPAYMENTDETAILS = JSON_COMPACT(JSON_SET(BPAYMENTDETAILS, '$.subscription.plan', 'LPRO'))
             WHERE CASE WHEN JSON_VALID(BPAYMENTDETAILS) THEN JSON_VALUE(BPAYMENTDETAILS, '$.subscription.plan') END = 'PRO'",
        );
        $this->addSql("UPDATE BUSER_LEVEL_GRANTS SET BLEVEL = 'LPRO' WHERE BLEVEL = 'PRO'");
        $this->addSql("UPDATE BSIGNUP_CODES SET BLEVEL = 'LPRO' WHERE BLEVEL = 'PRO'");
        $this->addSql("UPDATE BSUBSCRIPTIONS SET BLEVEL = 'LPRO', BNAME = 'Legacy Pro' WHERE BLEVEL = 'PRO'");
    }
}
