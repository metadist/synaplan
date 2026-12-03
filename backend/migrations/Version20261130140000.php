<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Project memory wall: mark the messages of chats that are in a project
 * today. Messages written from now on are marked when they are stored; this
 * covers the ones written before, so they stay behind the wall when their
 * chat leaves the project.
 *
 * Galera-safe: raw idempotent SQL, no Schema API.
 */
final class Version20261130140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark the messages of project chats with the project meta key';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO BMESSAGEMETA (BMESSAGEID, BMETAKEY, BMETAVALUE, BCREATED)
            SELECT m.BID, 'project', CAST(c.BPROJECTID AS CHAR), UNIX_TIMESTAMP()
            FROM BMESSAGES m
            INNER JOIN BCHATS c ON c.BID = m.BCHATID
            WHERE c.BPROJECTID IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1 FROM BMESSAGEMETA x WHERE x.BMESSAGEID = m.BID AND x.BMETAKEY = 'project'
              )");
    }

    public function down(Schema $schema): void
    {
        // The marks are kept: removing them would open project messages to personal memory.
    }
}
