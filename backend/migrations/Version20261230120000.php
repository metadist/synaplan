<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cloud watches that keep files searchable marked a new file as done before
 * anybody read it. Such a file has no text and no vectors, and its version is
 * known, so the cloud does not send it again. Its newest version goes back to
 * the files that wait, and the sweep has it read. A file that was read, or
 * that has failed since, is left alone.
 *
 * Each watch had stored a file of its own, so a cloud file in two watched
 * folders is there twice. Both watches now wait for the newest one, the file
 * the next version goes into, and it is read once. No file is deleted: a chat
 * or a project may use it. A copy with an older version leaves the search as
 * soon as the newest one is searchable (OutdatedCopies).
 *
 * Galera-safe: raw addSql, no Schema API. Idempotent: a file that waits is no
 * longer done, so a second run finds nothing. Only installations that had
 * turned `cloud_files` on have such rows.
 */
final class Version20261230120000 extends AbstractMigration
{
    private const UNREAD = <<<'SQL'
        SELECT i.BID AS BITEM, i.BWATCHID AS BWATCH,
               COALESCE((SELECT MAX(c.BID) FROM BFILES c
                          WHERE c.BUSERID = f.BUSERID AND c.BSOURCE = f.BSOURCE AND c.BSOURCEID = f.BSOURCEID
                            AND c.BSOURCEINSTANCE <=> f.BSOURCEINSTANCE
                            AND c.BEPHEMERAL = 0 AND c.BSOURCEDELETEDAT IS NULL), f.BID) AS BNEWESTFILE
          FROM BCLOUDWATCHITEMS i
          JOIN (SELECT MAX(BID) AS BNEWEST FROM BCLOUDWATCHITEMS WHERE BFILEID IS NOT NULL GROUP BY BWATCHID, BSOURCEID) n ON n.BNEWEST = i.BID
          JOIN BCLOUDWATCHES w ON w.BID = i.BWATCHID
          JOIN BFILES f ON f.BID = i.BFILEID
         WHERE w.BACTION = 'searchable'
           AND i.BSTATE = 'done'
           AND f.BVECTORSTATE = 'pending'
           AND TRIM(COALESCE(f.BFILETEXT, '')) = ''
           AND f.BSOURCEETAG = i.BVERSION
        SQL;

    public function getDescription(): string
    {
        return 'Have files of cloud watches read that were marked as done without being read';
    }

    public function up(Schema $schema): void
    {
        // The counters first: the second statement takes the rows out of the selection.
        $this->addSql(
            'UPDATE BCLOUDWATCHES w JOIN (SELECT u.BWATCH, COUNT(*) AS BTOTAL FROM ('.self::UNREAD.') u GROUP BY u.BWATCH) c ON c.BWATCH = w.BID '
            ."SET w.BCOUNTS = JSON_SET(w.BCOUNTS, '$.done', GREATEST(0, CAST(COALESCE(JSON_VALUE(w.BCOUNTS, '$.done'), 0) AS SIGNED) - c.BTOTAL)) "
            .'WHERE w.BCOUNTS IS NOT NULL'
        );
        $this->addSql(
            'UPDATE BCLOUDWATCHITEMS t JOIN (SELECT u.BITEM, u.BNEWESTFILE FROM ('.self::UNREAD.') u) c ON c.BITEM = t.BID '
            ."SET t.BSTATE = 'waiting', t.BREASON = NULL, t.BFILEID = c.BNEWESTFILE"
        );
    }

    public function down(Schema $schema): void
    {
        // Nothing to take back: the files are read, or wait to be read.
    }
}
