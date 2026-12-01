<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Why a file could not be read: BFILES.BFAILURE holds a short code (an
 * encrypted mail, no text, no speech) while the file is failed, NULL
 * otherwise. The Files page says it instead of a generic "try again".
 *
 * Idempotent: ADD / DROP COLUMN with IF [NOT] EXISTS.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BFILES.BFAILURE (why a file could not be read)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BFILES ADD COLUMN IF NOT EXISTS BFAILURE VARCHAR(32) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BFILES DROP COLUMN IF EXISTS BFAILURE');
    }
}
