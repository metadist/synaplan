<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The chat loop is on for everyone (PJ79): `LOOP.ENABLED` becomes 1 on every
 * install, and the row is added where it is missing. It was seeded off by
 * Version20261120090000.
 *
 * A stored `admins` becomes 1 too. It was the stage for testing the loop
 * before this switch, not an audience an operator keeps.
 *
 * An install that wants the classic path pins it from the environment:
 * `LOOP_ENABLED=0` (or `admins`). The variable wins over the row this
 * migration writes.
 *
 * Idempotent: an UPDATE, then an INSERT guarded by NOT EXISTS.
 */
final class Version20261216150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Turn the chat loop on for everyone: LOOP.ENABLED = 1';
    }

    public function up(Schema $schema): void
    {
        $this->store('1');
    }

    public function down(Schema $schema): void
    {
        $this->store('0');
    }

    private function store(string $value): void
    {
        $this->addSql(
            "UPDATE BCONFIG SET BVALUE = :val
            WHERE BOWNERID = 0 AND BGROUP = 'LOOP' AND BSETTING = 'ENABLED'",
            ['val' => $value],
        );
        $this->addSql(
            "INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE)
            SELECT 0, 'LOOP', 'ENABLED', :val FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'LOOP' AND BSETTING = 'ENABLED')",
            ['val' => $value],
        );
    }
}
