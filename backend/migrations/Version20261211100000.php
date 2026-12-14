<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A public link to one file: anyone with the token reads the file until
 * the link expires or its owner revokes it. One link per file; a new link
 * replaces the old one.
 *
 * Galera-safe: raw addSql only, IF NOT EXISTS, no Schema API, no foreign
 * keys. A link whose file is gone serves nothing and is removed when it
 * is next opened (FilePublicLinks).
 */
final class Version20261211100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add BFILELINKS for public links to a file';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS BFILELINKS (
            BID BIGINT AUTO_INCREMENT NOT NULL,
            BFILEID BIGINT NOT NULL,
            BUSERID BIGINT NOT NULL,
            BTOKEN VARCHAR(64) NOT NULL,
            BEXPIRES BIGINT DEFAULT NULL,
            BCREATED BIGINT NOT NULL,
            UNIQUE INDEX uniq_file_link_file (BFILEID),
            UNIQUE INDEX uniq_file_link_token (BTOKEN),
            INDEX idx_file_link_user (BUSERID),
            PRIMARY KEY (BID)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS BFILELINKS');
    }
}
