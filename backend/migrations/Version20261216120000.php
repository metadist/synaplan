<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Projects are on (PJ53): `PROJECTS.ENABLED` and `FILES.MAIL_ENABLED` become
 * 1 for every install, and a row is added where it is missing. Both were
 * seeded off by Version20261117120000 and Version20261201100000.
 *
 * A stored `PROJECTS.ENABLED` of `admins` stays: someone chose that audience,
 * and a migration does not hand the feature to more people than they did.
 *
 * An install that wants them off pins them from the environment:
 * `PROJECTS_ENABLED=0` (or `admins`) and `FEATURE_FILES_MAIL_ENABLED=false`.
 * The variable wins over the row this migration writes.
 *
 * Idempotent: an UPDATE, then an INSERT guarded by NOT EXISTS.
 */
final class Version20261216120000 extends AbstractMigration
{
    private const SWITCHES = [
        ['PROJECTS', 'ENABLED'],
        ['FILES', 'MAIL_ENABLED'],
    ];

    public function getDescription(): string
    {
        return 'Turn projects and mails as files on: PROJECTS.ENABLED and FILES.MAIL_ENABLED = 1';
    }

    public function up(Schema $schema): void
    {
        foreach (self::SWITCHES as [$group, $setting]) {
            $this->store($group, $setting, '1');
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::SWITCHES as [$group, $setting]) {
            $this->store($group, $setting, '0');
        }
    }

    private function store(string $group, string $setting, string $value): void
    {
        $this->addSql(
            "UPDATE BCONFIG SET BVALUE = :val
            WHERE BOWNERID = 0 AND BGROUP = :grp AND BSETTING = :setting
            AND NOT (BGROUP = 'PROJECTS' AND BSETTING = 'ENABLED' AND LOWER(TRIM(BVALUE)) IN ('admins', 'admin'))",
            ['val' => $value, 'grp' => $group, 'setting' => $setting],
        );
        $this->addSql(
            'INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE)
            SELECT 0, :grp, :setting, :val FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = :grpCheck AND BSETTING = :settingCheck)',
            ['grp' => $group, 'setting' => $setting, 'val' => $value, 'grpCheck' => $group, 'settingCheck' => $setting],
        );
    }
}
