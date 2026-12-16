<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Service\File\Mail\MailFilesConfig;
use App\Service\Project\ProjectsConfig;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A partner who installs with the Helm chart sets the files and projects
 * settings from env files. `CONFIG_FILES_*` and `CONFIG_PROJECTS_*` win over
 * the stored value; the switches keep their own variables.
 */
final class ProjectSettingsFromEnvTest extends TestCase
{
    public function testThePinTurnsMailsAsFilesOnWithoutAStoredRow(): void
    {
        $config = new MailFilesConfig($this->pinnedRepository(['CONFIG_FILES_MAIL_ENABLED' => 'true']));

        self::assertTrue($config->isEnabled());
    }

    public function testThePinTurnsMailsAsFilesOff(): void
    {
        $config = new MailFilesConfig($this->pinnedRepository(['CONFIG_FILES_MAIL_ENABLED' => '0']));

        self::assertFalse($config->isEnabled());
    }

    public function testThePinsLowerTheMailLimits(): void
    {
        $config = new MailFilesConfig($this->pinnedRepository([
            'CONFIG_PROJECTS_MAIL_MAX_ATTACHMENTS' => '10',
            'CONFIG_PROJECTS_MAIL_MAX_DEPTH' => '1',
        ]));

        self::assertSame(10, $config->maxAttachments());
        self::assertSame(1, $config->maxDepth());
    }

    public function testThePinsSetTheProjectLimits(): void
    {
        $config = new ProjectsConfig($this->pinnedRepository([
            'CONFIG_PROJECTS_MAX_SOURCES' => '200',
            'CONFIG_PROJECTS_INSTRUCTIONS_MAX_CHARS' => '2000',
            'CONFIG_PROJECTS_MAX_ITEMS' => '300',
        ]));

        self::assertSame(200, $config->maxSources());
        self::assertSame(2000, $config->instructionsMaxChars());
        self::assertSame(300, $config->maxItems());
    }

    public function testThePinCannotRaiseTheFilesOfAProjectAboveTheCap(): void
    {
        $config = new ProjectsConfig($this->pinnedRepository(['CONFIG_PROJECTS_MAX_SOURCES' => '5000']));

        self::assertSame(ProjectsConfig::DEFAULT_MAX_SOURCES, $config->maxSources());
    }

    public function testTheSwitchesKeepTheirOwnVariable(): void
    {
        self::assertFalse(ConfigEnvOverride::isOverridable(ProjectsConfig::GROUP, ProjectsConfig::ENABLED));
        self::assertFalse(ConfigEnvOverride::isOverridable(ProjectsConfig::GROUP, ProjectsConfig::BOARD_ENABLED));

        $config = new ProjectsConfig($this->pinnedRepository([]), envValue: 'admins');

        self::assertTrue($config->isEnabled());
        self::assertTrue($config->envOverride());
    }

    /**
     * The real repository over a fixed environment. A pinned setting is
     * answered from the environment and never reaches the database.
     *
     * @param array<string, string> $env
     */
    private function pinnedRepository(array $env): ConfigRepository
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getClassMetadata')->willReturn(new ClassMetadata(Config::class));

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return new ConfigRepository($registry, new ConfigEnvOverride($env));
    }
}
