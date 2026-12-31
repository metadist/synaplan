<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Empties the copy of the last message that a widget session carried. The
 * inbox reads the chat itself, and the copy outlived a deleted chat. The
 * column goes in a later release (docs/MIGRATIONS.md, "Dropping a column").
 *
 * Galera-safe: raw addSql only, no Schema API; running it again changes nothing.
 */
final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Empty the last message copied into the widget sessions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE BWIDGET_SESSIONS SET BLAST_MESSAGE_PREVIEW = NULL WHERE BLAST_MESSAGE_PREVIEW IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SELECT 1 -- the copy is not written again');
    }
}
