<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Service\Project\ProjectsAudience;
use App\Service\Project\ProjectsConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The switch for writing together in project chats: off, set by the operator, never wider than projects. */
final class ProjectsConfigSharingTest extends TestCase
{
    /**
     * @return iterable<string, array{0: array<string, string>, 1: string, 2: ProjectsAudience}>
     */
    public static function switches(): iterable
    {
        $on = ['ENABLED' => '1'];
        yield 'nothing is stored' => [$on, '', ProjectsAudience::Off];
        yield 'stored on' => [$on + ['SHARING_ENABLED' => '1'], '', ProjectsAudience::Everyone];
        yield 'the variable alone turns it on' => [$on, 'true', ProjectsAudience::Everyone];
        yield 'the variable wins over the stored on' => [$on + ['SHARING_ENABLED' => '1'], 'off', ProjectsAudience::Off];
        yield 'an unreadable variable pins nothing' => [$on + ['SHARING_ENABLED' => 'admins'], 'staff', ProjectsAudience::Admins];
        yield 'for paid plans' => [$on + ['SHARING_ENABLED' => 'paid'], '', ProjectsAudience::Paid];
        yield 'projects are off' => [['ENABLED' => '0', 'SHARING_ENABLED' => '1'], '1', ProjectsAudience::Off];
        yield 'projects are for admins' => [['ENABLED' => 'admins', 'SHARING_ENABLED' => '1'], '', ProjectsAudience::Admins];
        yield 'the board does not matter' => [$on + ['BOARD_ENABLED' => '1'], '', ProjectsAudience::Off];
    }

    /**
     * @param array<string, string> $stored
     */
    #[DataProvider('switches')]
    public function testWhoMayLetOthersWrite(array $stored, string $variable, ProjectsAudience $expected): void
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(static fn (int $owner, string $group, string $setting): ?string => $stored[$setting] ?? null);
        $config = new ProjectsConfig($repository, sharingEnvValue: $variable);

        self::assertSame($expected, $config->sharingAudience());
    }

    public function testTheSwitchHasItsOwnVariable(): void
    {
        self::assertSame('SHARING_ENABLED', ProjectsConfig::SHARING_ENABLED);
        self::assertFalse(ConfigEnvOverride::isOverridable(ProjectsConfig::GROUP, ProjectsConfig::SHARING_ENABLED), 'PROJECTS_SHARING_ENABLED is the one variable');
    }
}
