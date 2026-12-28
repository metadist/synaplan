<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The switch for taking a project along as one ZIP, off (PJ57):
 * `PROJECTS.EXPORT_ENABLED`. `PROJECTS_EXPORT_ENABLED` in the environment
 * wins over the row.
 *
 * Idempotent: an INSERT guarded by NOT EXISTS.
 */
final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the switch PROJECTS.EXPORT_ENABLED, off';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE)
            SELECT 0, 'PROJECTS', 'EXPORT_ENABLED', '0' FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'PROJECTS' AND BSETTING = 'EXPORT_ENABLED')"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'PROJECTS' AND BSETTING = 'EXPORT_ENABLED'");
    }
}
