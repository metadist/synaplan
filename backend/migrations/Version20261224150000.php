<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * How often a project's board was opened (PJ55): one row per project and
 * day with a count. It holds no content and not who opened it. The rows go
 * with their project (ProjectService::delete) and with the account
 * (ProjectEraser).
 *
 * Galera-safe: raw addSql only, IF NOT EXISTS, no Schema API, no foreign
 * key.
 */
final class Version20261224150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BPROJECTBOARDOPENS: how often a project board was opened, per project and day';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS BPROJECTBOARDOPENS (
            BPROJECTID BIGINT NOT NULL,
            BDAY DATE NOT NULL,
            BCOUNT INT NOT NULL,
            INDEX idx_project_board_opens_day (BDAY),
            PRIMARY KEY (BPROJECTID, BDAY)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS BPROJECTBOARDOPENS');
    }
}
