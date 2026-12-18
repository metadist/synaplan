<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A change the AI proposes to an item that is already on a project's board
 * ("the delivery is probably a week later", "this is done"). Until now such
 * a change was only reported once and gone after a reload. The item keeps
 * it in BPROPOSAL until the person says yes or no.
 *
 * Galera-safe: raw addSql, IF NOT EXISTS, no Schema API. Idempotent.
 */
final class Version20261218150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BPROJECTITEMS.BPROPOSAL (a proposed change to an item)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BPROJECTITEMS ADD COLUMN IF NOT EXISTS BPROPOSAL JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BPROJECTITEMS DROP COLUMN IF EXISTS BPROPOSAL');
    }
}
