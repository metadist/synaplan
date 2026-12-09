<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Rows made at runtime get BMODELS ids from 1,000,000 up.
 *
 * Catalog rows carry ids written by hand; an administrator's "Add model" and
 * every endpoint import take the auto-increment id. Both counted from the
 * same place: the next auto-increment id was the next free catalog id, so a
 * model added by hand took the id the next release gave a catalog row, and
 * ModelSeeder then kept the hand-added row and never wrote the catalog model.
 * New catalog rows now take ids from 10,000 ({@see \App\Model\ModelIdRange}),
 * and this floor keeps every runtime row above them.
 *
 * InnoDB never sets the counter at or below the highest id in use. The
 * statement runs only while the counter and the highest id are both below
 * the floor, so running it again changes nothing and never lowers a counter
 * that is already past it. On Galera the ALTER runs as total-order DDL on
 * every node; interleaved auto-increment steps keep their offsets above the
 * floor. Raw SQL, no Schema API (see AGENTS.md).
 *
 * down() leaves the counter alone: a higher counter breaks nothing, and
 * lowering it would hand runtime rows catalog ids again.
 */
final class Version20261209180000 extends AbstractMigration
{
    /** Must match ModelIdRange::RUNTIME_FLOOR; migrations do not import app code. */
    private const RUNTIME_FLOOR = 1_000_000;

    public function getDescription(): string
    {
        return 'Rows made at runtime get BMODELS ids from 1,000,000 up (auto-increment floor)';
    }

    public function up(Schema $schema): void
    {
        $counter = $this->connection->fetchOne(
            "SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'BMODELS'"
        );
        $highest = $this->connection->fetchOne('SELECT COALESCE(MAX(BID), 0) FROM BMODELS');

        if (is_numeric($counter) && (int) $counter >= self::RUNTIME_FLOOR) {
            $this->write('BMODELS auto-increment is already at or above the runtime floor.');

            return;
        }
        if (is_numeric($highest) && (int) $highest >= self::RUNTIME_FLOOR) {
            $this->write('BMODELS already holds a runtime id at or above the floor.');

            return;
        }

        $this->addSql(sprintf('ALTER TABLE BMODELS AUTO_INCREMENT = %d', self::RUNTIME_FLOOR));
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty: see the class comment.
    }

    public function isTransactional(): bool
    {
        // MariaDB commits implicitly on DDL.
        return false;
    }
}
