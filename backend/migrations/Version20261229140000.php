<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Who organizes the calendar event a project date came from, as the SHA-256
 * of the address, and the version of it the person said no to (PJ89). A
 * date from before has neither: it takes the next version whoever sends it,
 * as it did.
 *
 * Galera-safe: raw addSql, IF NOT EXISTS, no Schema API. Idempotent. Older
 * code names neither column, and both may be null.
 */
final class Version20261229140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the organizer (hashed) and the refused version of a calendar event to BPROJECTITEMS';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BPROJECTITEMS ADD COLUMN IF NOT EXISTS BSOURCEORGANIZER CHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE BPROJECTITEMS ADD COLUMN IF NOT EXISTS BSOURCEREFUSED VARCHAR(32) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BPROJECTITEMS DROP COLUMN IF EXISTS BSOURCEREFUSED');
        $this->addSql('ALTER TABLE BPROJECTITEMS DROP COLUMN IF EXISTS BSOURCEORGANIZER');
    }
}
