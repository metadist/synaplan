<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The addresses a person's calendar app reads a project's dates from (PJ37):
 * one row per person and project. BTOKEN is the hash the address is found by,
 * BTOKENSEALED the address itself, encrypted with the key of the
 * installation, so the dialog can show it again. The rows go with their
 * project (ProjectService::delete) and with the account (ProjectEraser).
 *
 * Galera-safe: raw addSql only, IF NOT EXISTS, no Schema API, no foreign
 * key.
 */
final class Version20261229100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BPROJECTMEMBERFEEDS: the calendar subscription address of a person for a project';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS BPROJECTMEMBERFEEDS (
            BID BIGINT AUTO_INCREMENT NOT NULL,
            BPROJECTID BIGINT NOT NULL,
            BUSERID BIGINT NOT NULL,
            BTOKEN CHAR(43) NOT NULL,
            BTOKENSEALED TEXT DEFAULT NULL,
            BTIMEZONE VARCHAR(64) DEFAULT NULL,
            BCREATED DATETIME NOT NULL,
            BLASTREADAT DATETIME DEFAULT NULL,
            UNIQUE INDEX uniq_project_member_feed (BPROJECTID, BUSERID),
            UNIQUE INDEX uniq_project_member_feed_token (BTOKEN),
            INDEX idx_project_member_feed_user (BUSERID),
            PRIMARY KEY (BID)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS BPROJECTMEMBERFEEDS');
    }
}
