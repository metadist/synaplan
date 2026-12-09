<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The steps of a chat run that stay in the chat: what the run thought, said
 * and called, in the order of its event log. The live log in Redis is gone
 * after the retention window; these rows are what the step list reads later.
 *
 * Galera-safe: raw addSql only, IF NOT EXISTS, no Schema API, no foreign
 * keys. Rows go with their run's account or chat, in code.
 */
final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BRUNSTEPS for the steps a chat run keeps in the chat';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS BRUNSTEPS (
            BID BIGINT AUTO_INCREMENT NOT NULL,
            BRUNID CHAR(26) NOT NULL,
            BSEQ INT NOT NULL,
            BEVENT VARCHAR(24) NOT NULL,
            BDATA JSON NOT NULL,
            BAT BIGINT NOT NULL,
            UNIQUE INDEX uniq_run_step (BRUNID, BSEQ),
            PRIMARY KEY (BID)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS BRUNSTEPS');
    }
}
