<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The brief the AI keeps about a project: one row per version, the highest
 * version of a project is the one in use. The pair of project and version
 * is unique, so two updates that start from the same version cannot both
 * be written.
 *
 * Galera-safe: raw addSql only, IF NOT EXISTS, no Schema API, no foreign
 * keys. Rows go with the project (ProjectService::delete) and with the
 * account (ProjectEraser), in code.
 */
final class Version20261210160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BPROJECTBRIEFS for the brief the AI keeps about a project';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS BPROJECTBRIEFS (
            BID BIGINT AUTO_INCREMENT NOT NULL,
            BPROJECTID BIGINT NOT NULL,
            BVERSION INT NOT NULL,
            BTEXT LONGTEXT NOT NULL,
            BCHATID BIGINT DEFAULT NULL,
            BAT BIGINT NOT NULL,
            UNIQUE INDEX uniq_project_brief_version (BPROJECTID, BVERSION),
            PRIMARY KEY (BID)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS BPROJECTBRIEFS');
    }
}
