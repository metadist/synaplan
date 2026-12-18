<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Deactivate the digests whose message is gone.
 *
 * Messages are only deleted with their chat or their account, and both
 * deactivate or remove the digests. A digest job that was still running for
 * a deleted chat stored its digest after the delete, as an active row: the
 * deleted chat came back as an "older conversation" in later chats. The
 * digest job now stores nothing for a message that is gone; this clears the
 * rows it left.
 *
 * Their Qdrant points stay; a search confirms every hit against an active
 * row whose message exists, so they no longer reach a prompt.
 *
 * The orphans are found with a plain read, which locks nothing, and updated
 * by primary key in chunks. One UPDATE joined over the whole table would
 * lock every digest row it scans, and every message it joins, on a
 * production cluster that keeps writing both.
 *
 * Idempotent: a second run finds no active row without a message.
 */
final class Version20261218120100 extends AbstractMigration
{
    private const FIND_ORPHANS = 'SELECT d.BID FROM BMESSAGEDIGESTS d
        LEFT JOIN BMESSAGES m ON m.BID = d.BMESSAGEID
        WHERE d.BACTIVE = 1 AND m.BID IS NULL';

    private const CHUNK = 500;

    public function getDescription(): string
    {
        return 'Deactivate message digests whose message was deleted';
    }

    public function up(Schema $schema): void
    {
        foreach (self::deactivations($this->connection) as $sql) {
            $this->addSql($sql);
        }
    }

    /**
     * @return list<string> one UPDATE per chunk of orphan ids, none when there are none
     */
    public static function deactivations(Connection $connection): array
    {
        $ids = array_map(intval(...), $connection->fetchFirstColumn(self::FIND_ORPHANS));
        $statements = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $statements[] = 'UPDATE BMESSAGEDIGESTS SET BACTIVE = 0 WHERE BACTIVE = 1 AND BID IN ('.implode(', ', $chunk).')';
        }

        return $statements;
    }

    public function down(Schema $schema): void
    {
        // Nothing to restore: a digest of a deleted message stays inactive.
    }
}
