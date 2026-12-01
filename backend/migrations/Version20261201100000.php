<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Mails as files (PJ49): seed `FILES.MAIL_ENABLED` off, so `.eml` and `.msg`
 * stay refused until an admin turns it on, and the two limits a mail is read
 * with (attachments per mail, mails inside mails).
 *
 * Galera-safe: raw idempotent inserts, no schema change.
 */
final class Version20261201100000 extends AbstractMigration
{
    private const SETTINGS = [
        ['FILES', 'MAIL_ENABLED', '0'],
        ['PROJECTS', 'MAIL_MAX_ATTACHMENTS', '25'],
        ['PROJECTS', 'MAIL_MAX_DEPTH', '2'],
    ];

    public function getDescription(): string
    {
        return 'Seed FILES.MAIL_ENABLED off and the mail limits PROJECTS.MAIL_MAX_ATTACHMENTS / MAIL_MAX_DEPTH';
    }

    public function up(Schema $schema): void
    {
        foreach (self::SETTINGS as [$group, $setting, $value]) {
            $this->addSql(
                'INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE)
                SELECT 0, :grp, :setting, :val FROM DUAL
                WHERE NOT EXISTS (SELECT 1 FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = :grpCheck AND BSETTING = :settingCheck)',
                ['grp' => $group, 'setting' => $setting, 'val' => $value, 'grpCheck' => $group, 'settingCheck' => $setting],
            );
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::SETTINGS as [$group, $setting]) {
            $this->addSql(
                'DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = :grp AND BSETTING = :setting',
                ['grp' => $group, 'setting' => $setting],
            );
        }
    }
}
