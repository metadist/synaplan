<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Service\Feature\FeatureFlagEnv;
use App\Service\File\Mail\MailFilesConfig;
use App\Service\Project\ProjectsConfig;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A partner who installs with the Helm chart sets the files and projects
 * settings from env files. `CONFIG_PROJECTS_*` wins over the stored limit;
 * the switches keep their own variables.
 */
final class ProjectSettingsFromEnvTest extends TestCase
{
    public function testThePinTurnsMailsAsFilesOnWithoutAStoredRow(): void
    {
        $config = new MailFilesConfig($this->storedRepository(null), new FeatureFlagEnv(['FEATURE_FILES_MAIL_ENABLED' => 'true']));

        self::assertTrue($config->isEnabled());
    }

    public function testThePinTurnsMailsAsFilesOffAlthoughTheStoredRowIsOn(): void
    {
        $config = new MailFilesConfig($this->storedRepository('1'), new FeatureFlagEnv(['FEATURE_FILES_MAIL_ENABLED' => '0']));

        self::assertFalse($config->isEnabled());
    }

    public function testAMailPinThatIsNeitherTrueNorFalseLeavesTheStoredRowInCharge(): void
    {
        $config = new MailFilesConfig($this->storedRepository('1'), new FeatureFlagEnv(['FEATURE_FILES_MAIL_ENABLED' => 'ture']));

        self::assertTrue($config->isEnabled());
    }

    public function testTheMailSwitchHasOneVariable(): void
    {
        self::assertFalse(ConfigEnvOverride::isOverridable(MailFilesConfig::GROUP, MailFilesConfig::ENABLED));

        $config = new MailFilesConfig($this->pinnedRepository(['CONFIG_FILES_MAIL_ENABLED' => '1']), new FeatureFlagEnv([]));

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

    public function testThePinCannotRaiseAMailLimitAboveTheCap(): void
    {
        $config = new MailFilesConfig($this->pinnedRepository([
            'CONFIG_PROJECTS_MAIL_MAX_ATTACHMENTS' => '1000',
            'CONFIG_PROJECTS_MAIL_MAX_DEPTH' => '9',
        ]));

        self::assertSame(MailFilesConfig::DEFAULT_MAX_ATTACHMENTS, $config->maxAttachments());
        self::assertSame(MailFilesConfig::DEFAULT_MAX_DEPTH, $config->maxDepth());
    }

    public function testThePinsSetTheProjectLimits(): void
    {
        $config = new ProjectsConfig($this->pinnedRepository([
            'CONFIG_PROJECTS_MAX_SOURCES' => '200',
            'CONFIG_PROJECTS_INSTRUCTIONS_MAX_CHARS' => '2000',
            'CONFIG_PROJECTS_MAX_ITEMS' => '300',
            'CONFIG_PROJECTS_BOARD_ITEMS_IN_PROMPT' => '25',
            'CONFIG_PROJECTS_BOARD_PROMPT_MAX_TOKENS' => '1200',
            'CONFIG_PROJECTS_NOTES_PROMPT_MAX_TOKENS' => '900',
        ]));

        self::assertSame(200, $config->maxSources());
        self::assertSame(2000, $config->instructionsMaxChars());
        self::assertSame(300, $config->maxItems());
        self::assertSame(25, $config->boardItemsInPrompt());
        self::assertSame(1200, $config->boardPromptMaxTokens());
        self::assertSame(900, $config->notesPromptMaxTokens());
    }

    public function testThePinMayAllowMoreThanTheOldCapOfFiveHundredFiles(): void
    {
        $config = new ProjectsConfig($this->pinnedRepository(['CONFIG_PROJECTS_MAX_SOURCES' => '5000']));

        self::assertSame(5000, $config->maxSources());
    }

    public function testThePinWinsOverTheStoredLimitOfAProject(): void
    {
        $stored = new Config();
        $stored->setValue('7');
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getClassMetadata')->willReturn(new ClassMetadata(Config::class));
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);
        $repository = $this->getStubBuilder(ConfigRepository::class)
            ->setConstructorArgs([$registry, new ConfigEnvOverride(['CONFIG_PROJECTS_MAX_ITEMS' => '30'])])
            ->onlyMethods(['findOneBy'])
            ->getStub();
        $repository->method('findOneBy')->willReturn($stored);
        $config = new ProjectsConfig($repository);

        self::assertSame(30, $config->maxItems());
        self::assertSame(7, $config->maxSources(), 'without a variable the stored limit holds');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadablePins(): iterable
    {
        yield 'a word' => ['many'];
        yield 'a number with a typo' => ['5OO'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'a fraction' => ['2.5'];
    }

    #[DataProvider('unreadablePins')]
    public function testAnUnreadablePinLeavesTheStoredLimitInCharge(string $pin): void
    {
        $stored = new Config();
        $stored->setValue('100');

        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturn($pin);
        $repository->method('pinned')->willReturn($pin);
        $repository->method('findByOwnerGroupAndSetting')->willReturn($stored);

        self::assertSame(100, (new ProjectsConfig($repository))->maxSources());
    }

    public function testAnUnreadablePinWithoutAStoredRowSetsNoLimit(): void
    {
        $config = new ProjectsConfig($this->pinnedRepository(['CONFIG_PROJECTS_MAX_ITEMS' => 'many', 'CONFIG_PROJECTS_MAX_SOURCES' => 'many']));

        self::assertNull($config->maxItems());
        self::assertNull($config->maxSources());
    }

    public function testTheSwitchesKeepTheirOwnVariable(): void
    {
        self::assertFalse(ConfigEnvOverride::isOverridable(ProjectsConfig::GROUP, ProjectsConfig::ENABLED));
        self::assertFalse(ConfigEnvOverride::isOverridable(ProjectsConfig::GROUP, ProjectsConfig::BOARD_ENABLED));
        self::assertFalse(ConfigEnvOverride::isOverridable(ProjectsConfig::GROUP, ProjectsConfig::CALENDAR_FEED_ENABLED));
        self::assertFalse(ConfigEnvOverride::isOverridable(ProjectsConfig::GROUP, ProjectsConfig::EXPORT_ENABLED));
        self::assertFalse(ConfigEnvOverride::isOverridable(ProjectsConfig::GROUP, ProjectsConfig::SHARING_ENABLED));

        $ignored = new ProjectsConfig($this->pinnedRepository([
            'CONFIG_PROJECTS_ENABLED' => '1',
            'CONFIG_PROJECTS_BOARD_ENABLED' => '1',
            'CONFIG_PROJECTS_SHARING_ENABLED' => '1',
        ]));

        self::assertFalse($ignored->isEnabled());
        self::assertNull($ignored->envOverride());

        $config = new ProjectsConfig($this->pinnedRepository([]), envValue: 'admins');

        self::assertTrue($config->isEnabled());
        self::assertTrue($config->envOverride());
    }

    private function storedRepository(?string $stored): ConfigRepository
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturn($stored);

        return $repository;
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
