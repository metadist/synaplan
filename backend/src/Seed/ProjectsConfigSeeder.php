<?php

declare(strict_types=1);

namespace App\Seed;

use App\Service\File\Mail\MailFilesConfig;
use App\Service\Project\ProjectsConfig;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Idempotent seeder for the projects switch and for mails as files
 * (BCONFIG, ownerId=0).
 *
 * Insert-if-missing only: a stored value is never touched. Seeds ON (`1`),
 * so a database whose rows were loaded after the migrations (fixtures on a
 * dev or test stack) has both on like an install that ran
 * Version20261216120000. `PROJECTS_ENABLED` and `FEATURE_FILES_MAIL_ENABLED`
 * in the environment still win.
 */
#[AsTaggedItem(priority: 143)]
final readonly class ProjectsConfigSeeder implements SeederInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function label(): string
    {
        return 'projects';
    }

    public function description(): string
    {
        return 'BCONFIG, PROJECTS.ENABLED and FILES.MAIL_ENABLED, ownerId=0 — default ON';
    }

    public function seed(): SeedResult
    {
        return BConfigSeeder::insertIfMissing($this->connection, 'projects_config', [
            ['ownerId' => 0, 'group' => ProjectsConfig::GROUP, 'setting' => ProjectsConfig::ENABLED, 'value' => '1'],
            ['ownerId' => 0, 'group' => MailFilesConfig::GROUP, 'setting' => MailFilesConfig::ENABLED, 'value' => '1'],
        ]);
    }
}
