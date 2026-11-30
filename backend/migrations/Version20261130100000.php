<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Prompt-injection guard: seed `GUARD.EMAIL_ENABLED` and
 * `GUARD.WHATSAPP_ENABLED` on and `GUARD.MIN_CONFIDENCE` at 80. A missing row
 * means the same; the rows give admins a switch per channel to turn off.
 *
 * Galera-safe: raw idempotent SQL, no Schema API.
 */
final class Version20261130100000 extends AbstractMigration
{
    private const ROWS = [
        'EMAIL_ENABLED' => '1',
        'WHATSAPP_ENABLED' => '1',
        'MIN_CONFIDENCE' => '80',
    ];

    public function getDescription(): string
    {
        return 'Seed the GUARD switches for email and WhatsApp and the minimum confidence';
    }

    public function up(Schema $schema): void
    {
        foreach (self::ROWS as $setting => $value) {
            $this->addSql("INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE)
                SELECT 0, 'GUARD', '{$setting}', '{$value}' FROM DUAL
                WHERE NOT EXISTS (SELECT 1 FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'GUARD' AND BSETTING = '{$setting}')");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'GUARD' AND BSETTING IN ('EMAIL_ENABLED', 'WHATSAPP_ENABLED', 'MIN_CONFIDENCE')");
    }
}
