<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * BMESSAGES.BAUTHORID: who wrote an incoming message, for chats several
 * people write in. Null means the account of the chat (BUSERID) did, which
 * is true for every stored row, so no row is changed.
 *
 * BMESSAGES is the largest table and is written to while this runs. A
 * nullable last column is added without a copy of the table, and the index
 * is built beside the writers. Code that does not know the column leaves it
 * out of its inserts.
 *
 * Galera-safe: raw addSql only, IF NOT EXISTS, no Schema API.
 */
final class Version20261228140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BMESSAGES.BAUTHORID, the person who wrote a message';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BMESSAGES ADD COLUMN IF NOT EXISTS BAUTHORID BIGINT DEFAULT NULL');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_message_author ON BMESSAGES (BAUTHORID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BMESSAGES DROP INDEX IF EXISTS idx_message_author');
        $this->addSql('ALTER TABLE BMESSAGES DROP COLUMN IF EXISTS BAUTHORID');
    }
}
