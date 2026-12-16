<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * MCP / NODE_TIMEOUT: 15 → 60 seconds. A connected tool runs in the chat
 * loop's worker, and a server that writes its answer before it sends it
 * (DeepWiki takes 10–40 s) hit the old quiet time on every call. Only the
 * seeded value moves; an operator's own value stays.
 *
 * Idempotent: the UPDATE matches the old default only.
 */
final class Version20261215160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Raise the seeded MCP tool call timeout from 15 to 60 seconds';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE BCONFIG SET BVALUE = '60' WHERE BOWNERID = 0 AND BGROUP = 'MCP' AND BSETTING = 'NODE_TIMEOUT' AND BVALUE = '15'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE BCONFIG SET BVALUE = '15' WHERE BOWNERID = 0 AND BGROUP = 'MCP' AND BSETTING = 'NODE_TIMEOUT' AND BVALUE = '60'");
    }
}
