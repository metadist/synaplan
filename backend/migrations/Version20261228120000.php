<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Dates of a project's board and calendar files. A date gets a place. The
 * other three say which event of a calendar file an item came from, so a
 * later version of the same event finds its item: the SHA-256 of the
 * event's UID, the original start of one occurrence of a series (UTC), and
 * the version last seen, so an older one that arrives late changes nothing.
 *
 * Galera-safe: raw addSql, IF NOT EXISTS, no Schema API. Idempotent.
 */
final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the place of a project date and the calendar event it came from to BPROJECTITEMS';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BPROJECTITEMS ADD COLUMN IF NOT EXISTS BPLACE VARCHAR(200) DEFAULT NULL');
        $this->addSql('ALTER TABLE BPROJECTITEMS ADD COLUMN IF NOT EXISTS BSOURCEUID CHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE BPROJECTITEMS ADD COLUMN IF NOT EXISTS BSOURCEOCCURRENCE DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE BPROJECTITEMS ADD COLUMN IF NOT EXISTS BSOURCEVERSION VARCHAR(32) DEFAULT NULL');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_project_item_source_uid ON BPROJECTITEMS (BPROJECTID, BSOURCEUID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_project_item_source_uid ON BPROJECTITEMS');
        $this->addSql('ALTER TABLE BPROJECTITEMS DROP COLUMN IF EXISTS BSOURCEVERSION');
        $this->addSql('ALTER TABLE BPROJECTITEMS DROP COLUMN IF EXISTS BSOURCEOCCURRENCE');
        $this->addSql('ALTER TABLE BPROJECTITEMS DROP COLUMN IF EXISTS BSOURCEUID');
        $this->addSql('ALTER TABLE BPROJECTITEMS DROP COLUMN IF EXISTS BPLACE');
    }
}
