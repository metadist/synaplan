<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The partner registry (roadmap row 60, step PH1): who sells the install to
 * whom. A partner is a row of its own, never a group, so two customers of
 * one partner share nothing. An account has at most one partner.
 *
 * Idempotent: both statements are `CREATE TABLE IF NOT EXISTS`. No foreign
 * keys, like `BGROUPMEMBERS`: the services and the erasers keep the links.
 */
final class Version20261219100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partner registry: BPARTNERS and BPARTNERCUSTOMERS';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS BPARTNERS (
                BID BIGINT NOT NULL AUTO_INCREMENT,
                BSLUG VARCHAR(32) NOT NULL,
                BNAME VARCHAR(128) NOT NULL,
                BDISTRIBUTORID BIGINT DEFAULT NULL,
                BSTATUS VARCHAR(16) NOT NULL DEFAULT 'active',
                BAFFILIATEREF VARCHAR(64) DEFAULT NULL,
                BCREATED BIGINT NOT NULL,
                BUPDATED BIGINT NOT NULL,
                PRIMARY KEY (BID),
                UNIQUE KEY uniq_partner_slug (BSLUG),
                UNIQUE KEY uniq_partner_affiliate (BAFFILIATEREF),
                KEY idx_partner_distributor (BDISTRIBUTORID)
            ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ENGINE=InnoDB",
        );
        $this->addSql(
            "CREATE TABLE IF NOT EXISTS BPARTNERCUSTOMERS (
                BUSERID BIGINT NOT NULL,
                BPARTNERID BIGINT NOT NULL,
                BVIA VARCHAR(16) NOT NULL,
                BROLE VARCHAR(16) NOT NULL DEFAULT 'customer',
                BROLEVIA VARCHAR(16) DEFAULT NULL,
                BCREATED BIGINT NOT NULL,
                PRIMARY KEY (BUSERID),
                KEY idx_partnercustomer_partner (BPARTNERID)
            ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ENGINE=InnoDB",
        );
    }

    public function down(Schema $schema): void
    {
        // The tables hold who brought which customer; a rollback keeps them.
    }
}
