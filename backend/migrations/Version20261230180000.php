<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Finds the runs of a chat without reading the table. Opening a chat,
 * deleting it and handing a guest's chat to an account all ask for them.
 *
 * On a single server the index is built beside the writers. A Galera cluster
 * takes no writes until it is built. It makes the table look new to
 * `app:runs:prune`, which then deletes nothing for a day.
 *
 * Galera-safe: raw addSql only, IF NOT EXISTS, no Schema API.
 */
final class Version20261230180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index BRUNS by chat';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_run_chat ON BRUNS (BCHATID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_run_chat ON BRUNS');
    }
}
