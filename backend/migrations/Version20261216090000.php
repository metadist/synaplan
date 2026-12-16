<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Content moderation review flow.
 *
 * BCONTENT_REPORTS learns what kind of report it is (feedback on an AI answer
 * in the reporter's own chat, or content someone else shared), the chat a
 * message report points at, a snapshot of the reported content as evidence,
 * the address of a reporter without an account, and the decision: the action
 * taken, the operator's note (the statement of reasons) and when the people
 * involved were told.
 *
 * BMODERATION_BLOCKS holds content an operator removed from sharing. A
 * blocked chat cannot be made public or shared again, a blocked file cannot
 * get a public link, until an operator lifts the block.
 *
 * Existing reports: a report whose reported user is the reporter was always
 * an AI answer in the reporter's own chat. It becomes `ai_output` and loses
 * the reported user, so the operator is no longer offered to suspend the
 * person who reported.
 *
 * Idempotent raw SQL (IF [NOT] EXISTS), no foreign keys (Galera).
 */
final class Version20261216090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Content moderation: report kind, snapshot and decision on BCONTENT_REPORTS; BMODERATION_BLOCKS';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE BCONTENT_REPORTS ADD COLUMN IF NOT EXISTS BKIND VARCHAR(24) DEFAULT 'shared_content' NOT NULL AFTER BREPORTERID");
        $this->addSql('ALTER TABLE BCONTENT_REPORTS ADD COLUMN IF NOT EXISTS BCHATID BIGINT DEFAULT NULL AFTER BCONTENTID');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS ADD COLUMN IF NOT EXISTS BSNAPSHOT LONGTEXT DEFAULT NULL AFTER BDETAILS');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS ADD COLUMN IF NOT EXISTS BREPORTEREMAIL VARCHAR(255) DEFAULT NULL AFTER BREPORTERID');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS ADD COLUMN IF NOT EXISTS BACTION VARCHAR(24) DEFAULT NULL AFTER BSTATUS');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS ADD COLUMN IF NOT EXISTS BDECISIONNOTE LONGTEXT DEFAULT NULL AFTER BACTION');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS ADD COLUMN IF NOT EXISTS BNOTIFIEDAT VARCHAR(20) DEFAULT NULL AFTER BREVIEWEDAT');
        $this->addSql('CREATE INDEX IF NOT EXISTS IDX_CONTENT_REPORT_CHAT ON BCONTENT_REPORTS (BCHATID)');

        $this->addSql(<<<'SQL'
            UPDATE BCONTENT_REPORTS r
              JOIN BMESSAGES m ON m.BID = r.BCONTENTID
               SET r.BCHATID = m.BCHATID
             WHERE r.BCONTENTTYPE = 'message' AND r.BCHATID IS NULL
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE BCONTENT_REPORTS
               SET BKIND = 'ai_output', BREPORTEDUSERID = NULL
             WHERE BREPORTEDUSERID = BREPORTERID
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS BMODERATION_BLOCKS (
              BID BIGINT AUTO_INCREMENT NOT NULL,
              BCONTENTTYPE VARCHAR(24) NOT NULL,
              BCONTENTID BIGINT NOT NULL,
              BOWNERID BIGINT NOT NULL,
              BREPORTID BIGINT DEFAULT NULL,
              BBLOCKEDBY BIGINT NOT NULL,
              BCREATED VARCHAR(20) NOT NULL,
              PRIMARY KEY(BID)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS UNIQ_MODERATION_BLOCK_CONTENT ON BMODERATION_BLOCKS (BCONTENTTYPE, BCONTENTID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS BMODERATION_BLOCKS');
        $this->addSql('DROP INDEX IF EXISTS IDX_CONTENT_REPORT_CHAT ON BCONTENT_REPORTS');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS DROP COLUMN IF EXISTS BNOTIFIEDAT');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS DROP COLUMN IF EXISTS BDECISIONNOTE');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS DROP COLUMN IF EXISTS BACTION');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS DROP COLUMN IF EXISTS BREPORTEREMAIL');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS DROP COLUMN IF EXISTS BSNAPSHOT');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS DROP COLUMN IF EXISTS BCHATID');
        $this->addSql('ALTER TABLE BCONTENT_REPORTS DROP COLUMN IF EXISTS BKIND');
    }
}
