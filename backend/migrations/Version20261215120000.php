<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * BMODELS.BCATALOGKEY: the catalog key (`service:providerId:tag`) of a row
 * the catalog wrote, NULL for a model an administrator added. The key is the
 * identity of a catalog model; its BID differs between installs
 * ({@see \App\Model\ModelCatalog::localIdByKey()}). The unique index keeps
 * two rows from claiming one catalog model, also when two nodes seed at the
 * same time.
 *
 * The column starts empty. ModelSeeder gives every row it wrote its key on
 * the next `app:seed`, which the container entrypoint runs right after the
 * migrations ({@see \App\Seed\ModelSeeder::adopt()}).
 *
 * Idempotent: ADD / DROP COLUMN and CREATE / DROP INDEX with IF [NOT] EXISTS.
 */
final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BMODELS.BCATALOGKEY (the catalog key of a catalog model, unique)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE BMODELS ADD COLUMN IF NOT EXISTS BCATALOGKEY VARCHAR(191) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_bmodels_catalogkey ON BMODELS (BCATALOGKEY)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS uniq_bmodels_catalogkey ON BMODELS');
        $this->addSql('ALTER TABLE BMODELS DROP COLUMN IF EXISTS BCATALOGKEY');
    }
}
