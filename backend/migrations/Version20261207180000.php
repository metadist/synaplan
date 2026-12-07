<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The WordPress wizard stored its RAG chunks (BRAG.BMID) under the id of the
 * BMESSAGES row it writes next to each upload. Everything that reads BRAG
 * treats BMID as the BFILES id, so those chunks showed no or a wrong file
 * name and survived the file's deletion. This moves each chunk to the file
 * of the same account with the same path as its message.
 *
 * Paths compare byte for byte, not by the case-insensitive collation.
 * A chunk stays as it is when its message has no such file, when the path
 * matches more than one file, or when its BMID is already a file of that
 * account (a chunk already moved, or one we cannot tell apart from one).
 * That last rule also makes a second run change nothing.
 *
 * MariaDB only. Qdrant points are not touched: their ids embed the file id
 * and they live outside this database.
 */
final class Version20261207180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Key WordPress wizard RAG chunks by the BFILES id instead of the BMESSAGES id';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE BRAG r
            JOIN BMESSAGES m
              ON m.BID = r.BMID
             AND m.BUSERID = r.BUID
             AND m.BPROVIDX = 'WORDPRESS'
             AND m.BMESSTYPE = 'RAG'
             AND m.BFILE = 1
            SET r.BMID = (
              SELECT f.BID FROM BFILES f
              WHERE f.BUSERID = m.BUSERID AND CAST(f.BFILEPATH AS BINARY) = CAST(m.BFILEPATH AS BINARY)
            )
            WHERE r.BGROUPKEY = 'WORDPRESS_WIZARD'
              AND m.BFILEPATH <> ''
              AND (
                SELECT COUNT(*) FROM BFILES f
                WHERE f.BUSERID = m.BUSERID AND CAST(f.BFILEPATH AS BINARY) = CAST(m.BFILEPATH AS BINARY)
              ) = 1
              AND NOT EXISTS (
                SELECT 1 FROM BFILES x WHERE x.BID = r.BMID AND x.BUSERID = r.BUID
              )
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. The message ids were the bug; putting them back
        // would hide the chunks from their files again.
    }
}
