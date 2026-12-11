<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reload credit that outlives the billing month.
 *
 * BBILLING_RELOADS holds one row per reload of a usage budget. The pair of
 * account and BOPEN is unique, and BOPEN is 1 or NULL, so an account has at
 * most one open reload while any number of settled ones stay. The invoice id
 * is unique, so one invoice is credited once.
 *
 * BUSER_CREDIT_PERIODS holds one row per billing month of an account with
 * credit. While the month runs the row keeps the budget the plan includes;
 * BCHARGED and BCREDIT_USED are NULL. When the month has ended the two are
 * filled once: that closes it. The account and the month start are the
 * primary key, so a month has one row.
 *
 * Galera-safe: raw addSql only, IF NOT EXISTS, no Schema API, no foreign
 * keys. Both tables are new; nothing existing is changed.
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BBILLING_RELOADS and BUSER_CREDIT_PERIODS for reload credit that carries over';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS BBILLING_RELOADS (
            BID BIGINT AUTO_INCREMENT NOT NULL,
            BUSERID BIGINT NOT NULL,
            BAMOUNT NUMERIC(10, 2) NOT NULL,
            BSTATUS VARCHAR(32) NOT NULL,
            BTRIGGER VARCHAR(16) NOT NULL,
            BOPEN TINYINT(1) DEFAULT NULL,
            BSTRIPE_INVOICE_ID VARCHAR(255) DEFAULT NULL,
            BHOSTED_URL VARCHAR(2048) DEFAULT NULL,
            BERROR_CODE VARCHAR(64) DEFAULT NULL,
            BCREATED BIGINT NOT NULL,
            BUPDATED BIGINT NOT NULL,
            UNIQUE INDEX uniq_reload_invoice (BSTRIPE_INVOICE_ID),
            UNIQUE INDEX uniq_reload_open (BUSERID, BOPEN),
            PRIMARY KEY (BID)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE IF NOT EXISTS BUSER_CREDIT_PERIODS (
            BUSERID BIGINT NOT NULL,
            BPERIOD_START BIGINT NOT NULL,
            BPERIOD_END BIGINT NOT NULL,
            BINCLUDED NUMERIC(10, 2) NOT NULL,
            BCHARGED NUMERIC(12, 6) DEFAULT NULL,
            BCREDIT_USED NUMERIC(12, 6) DEFAULT NULL,
            BCREATED BIGINT NOT NULL,
            PRIMARY KEY (BUSERID, BPERIOD_START)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS BUSER_CREDIT_PERIODS');
        $this->addSql('DROP TABLE IF EXISTS BBILLING_RELOADS');
    }
}
