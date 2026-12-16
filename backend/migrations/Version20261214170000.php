<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * When an account was last active, and how. BUSER.BLASTACTIVE holds the Unix
 * time of its latest sign-in, token refresh, authenticated call or channel
 * turn, 0 when none was recorded. BUSER.BLASTACTIVEVIA holds the channel
 * ({@see \App\Model\AccountActivityChannel}). Admin → People → Users shows
 * both and sorts by the time; the index serves that sort.
 *
 * Existing accounts start at 0. Nothing older is copied in: no table holds
 * the time of a password sign-in, and the traces that do exist (API key use,
 * refresh-token expiry, provider sign-in dates) each cover one kind of
 * activity, so a copied value would look exact without being exact.
 *
 * Idempotent: ADD / DROP COLUMN and CREATE / DROP INDEX with IF [NOT] EXISTS.
 */
final class Version20261214170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BUSER.BLASTACTIVE and BUSER.BLASTACTIVEVIA (when and how an account was last active)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "ALTER TABLE BUSER
                ADD COLUMN IF NOT EXISTS BLASTACTIVE BIGINT DEFAULT 0 NOT NULL,
                ADD COLUMN IF NOT EXISTS BLASTACTIVEVIA VARCHAR(16) DEFAULT '' NOT NULL"
        );
        $this->addSql('CREATE INDEX IF NOT EXISTS BLASTACTIVE ON BUSER (BLASTACTIVE)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS BLASTACTIVE ON BUSER');
        $this->addSql('ALTER TABLE BUSER DROP COLUMN IF EXISTS BLASTACTIVEVIA, DROP COLUMN IF EXISTS BLASTACTIVE');
    }
}
