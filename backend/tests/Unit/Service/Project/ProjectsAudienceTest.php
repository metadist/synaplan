<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Repository\ConfigRepository;
use App\Service\Project\ProjectsAudience;
use App\Service\Project\ProjectsConfig;
use PHPUnit\Framework\TestCase;

/**
 * The projects switch has four positions: off, on for admins only, on for
 * paid plans, on for everyone. Anything it cannot read is off.
 */
final class ProjectsAudienceTest extends TestCase
{
    public function testAMissingRowIsOff(): void
    {
        self::assertSame(ProjectsAudience::Off, $this->config([])->audience());
        self::assertFalse($this->config([])->isEnabled());
    }

    public function testTheStoredRowNamesAdminsOnly(): void
    {
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => 'admins'])->audience());
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => ' Admins '])->audience());
        self::assertTrue($this->config(['ENABLED' => 'admins'])->isEnabled(), 'the feature exists, so its routes are not gated away');
    }

    public function testTheStoredRowNamesPaidPlans(): void
    {
        self::assertSame(ProjectsAudience::Paid, $this->config(['ENABLED' => 'paid'])->audience());
        self::assertSame(ProjectsAudience::Paid, $this->config(['ENABLED' => ' Paid '])->audience());
        self::assertTrue($this->config(['ENABLED' => 'paid'])->isEnabled(), 'the feature exists, so its routes are not gated away');
        self::assertTrue($this->config(['ENABLED' => '0'], 'paid')->envOverride());
    }

    public function testEachPositionHoldsTheOneBeforeIt(): void
    {
        $order = [ProjectsAudience::Off, ProjectsAudience::Admins, ProjectsAudience::Paid, ProjectsAudience::Everyone];
        foreach ($order as $i => $narrow) {
            foreach (\array_slice($order, $i) as $wide) {
                self::assertSame($narrow, $narrow->narrowerOf($wide));
                self::assertSame($narrow, $wide->narrowerOf($narrow));
            }
        }
    }

    public function testOnStaysOnForEveryone(): void
    {
        self::assertSame(ProjectsAudience::Everyone, $this->config(['ENABLED' => '1'])->audience());
        self::assertSame(ProjectsAudience::Everyone, $this->config(['ENABLED' => 'true'])->audience());
    }

    public function testAValueItDoesNotKnowIsOff(): void
    {
        self::assertSame(ProjectsAudience::Off, $this->config(['ENABLED' => 'staff'])->audience());
        self::assertSame(ProjectsAudience::Off, $this->config(['ENABLED' => ''])->audience());
    }

    public function testTheEnvironmentPinsEveryPosition(): void
    {
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => '1'], 'admins')->audience());
        self::assertSame(ProjectsAudience::Off, $this->config(['ENABLED' => 'admins'], '0')->audience());
        self::assertSame(ProjectsAudience::Everyone, $this->config(['ENABLED' => 'admins'], '1')->audience());
        self::assertSame(ProjectsAudience::Paid, $this->config(['ENABLED' => '1'], 'paid')->audience());
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => 'paid'], 'admins')->audience());
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => 'admins'], 'staff')->audience(), 'an unreadable variable pins nothing');
    }

    public function testTheBoardFollowsTheSwitchForAdmins(): void
    {
        self::assertTrue($this->config(['ENABLED' => 'admins', 'BOARD_ENABLED' => '1'])->isBoardEnabled());
        self::assertFalse($this->config(['ENABLED' => 'admins'])->isBoardEnabled());
    }

    /**
     * @param array<string, string> $stored
     */
    private function config(array $stored, string $env = ''): ProjectsConfig
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(static fn (int $owner, string $group, string $setting): ?string => $stored[$setting] ?? null);

        return new ProjectsConfig($repository, $env);
    }
}
