<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Project files (PJ50, §0 #149): one row per file of a project beside its
 * BFILES row. It holds the group the file is shown under, who set that group
 * (`ai` or `person`; the sorter never changes a `person` row), the one line of
 * what was read, where the file came from and, for an attachment, its mail.
 *
 * Every source that exists gets its row, its origin taken from
 * BFILES.BSOURCE. A mail attachment (`mail_attachment`) keeps its mail in
 * BPARENTFILEID. Running the migration twice changes nothing.
 *
 * Galera-safe: raw addSql only, IF NOT EXISTS everywhere, no Schema API, no
 * foreign keys. Rows go with the file (ProjectFileRowRemoval), with the
 * project (ProjectService::delete) and with the account (ProjectEraser).
 */
final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BPROJECTFILES and give every existing project source its row';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS BPROJECTFILES (
            BFILEID BIGINT NOT NULL,
            BPROJECTID BIGINT NOT NULL,
            BGROUP VARCHAR(64) DEFAULT NULL,
            BGROUPBY VARCHAR(8) NOT NULL DEFAULT \'ai\',
            BSUMMARY VARCHAR(300) DEFAULT NULL,
            BORIGIN VARCHAR(8) NOT NULL,
            BPARENTFILEID BIGINT DEFAULT NULL,
            BCHATID BIGINT DEFAULT NULL,
            BTAKENAT DATETIME DEFAULT NULL,
            BMETA JSON DEFAULT NULL,
            BVISIBILITY VARCHAR(8) NOT NULL DEFAULT \'project\',
            BADDEDBY BIGINT NOT NULL,
            BCREATED DATETIME NOT NULL,
            INDEX idx_project_file_project (BPROJECTID),
            INDEX idx_project_file_group (BPROJECTID, BGROUP),
            INDEX idx_project_file_parent (BPARENTFILEID),
            INDEX idx_project_file_chat (BCHATID),
            PRIMARY KEY (BFILEID)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql("INSERT IGNORE INTO BPROJECTFILES (BFILEID, BPROJECTID, BGROUPBY, BORIGIN, BPARENTFILEID, BVISIBILITY, BADDEDBY, BCREATED)
            SELECT f.BID, p.BID, 'ai',
                CASE f.BSOURCE
                    WHEN 'project_link' THEN 'link'
                    WHEN 'project_text' THEN 'text'
                    WHEN 'mail_attachment' THEN 'mail'
                    ELSE 'upload'
                END,
                CASE WHEN f.BSOURCE = 'mail_attachment' AND f.BSOURCEID REGEXP '^[0-9]{1,18}$'
                    THEN CAST(f.BSOURCEID AS UNSIGNED) ELSE NULL END,
                'project', p.BUSERID, FROM_UNIXTIME(f.BCREATEDAT)
            FROM BFILES f
            INNER JOIN BPROJECTS p ON p.BUSERID = f.BUSERID AND p.BGROUPKEY = f.BGROUPKEY
            WHERE NOT EXISTS (SELECT 1 FROM BPROJECTFILES pf WHERE pf.BFILEID = f.BID)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS BPROJECTFILES');
    }
}
