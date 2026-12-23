<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The written status of a project's board: two or three sentences a model
 * writes after the board changed, and when it wrote them. Both are empty
 * until the first status is written.
 *
 * Idempotent: `ADD COLUMN IF NOT EXISTS`.
 */
final class Version20261222100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Projects: BSTATUSTEXT and BSTATUSAT, the written status of the board';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BPROJECTS ADD COLUMN IF NOT EXISTS BSTATUSTEXT TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE BPROJECTS ADD COLUMN IF NOT EXISTS BSTATUSAT DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BPROJECTS DROP COLUMN IF EXISTS BSTATUSTEXT');
        $this->addSql('ALTER TABLE BPROJECTS DROP COLUMN IF EXISTS BSTATUSAT');
    }
}
