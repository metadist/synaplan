<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The request behind "Continue response" is stored hidden, but the turn that
 * answered it marked it complete (or cancelled, or failed), so it showed in
 * the transcript as a user message. New turns keep it hidden; this hides the
 * rows already stored.
 *
 * Idempotent: an UPDATE that skips rows already hidden.
 */
final class Version20261218090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hide stored "Continue your previous response." requests';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "UPDATE BMESSAGES SET BSTATUS = 'hidden'
            WHERE BDIRECT = 'IN' AND BTOPIC = 'CONTINUE'
            AND BTEXT = 'Continue your previous response.'
            AND BSTATUS <> 'hidden'",
        );
    }

    public function down(Schema $schema): void
    {
        // A hidden request has no status to go back to.
    }
}
