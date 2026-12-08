<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsAudience;
use App\Service\Project\ProjectsConfig;
use PHPUnit\Framework\TestCase;

/**
 * Who has projects. While the switch says "admins", everyone else gets what
 * "off" gives: nothing.
 */
final class ProjectsAccessTest extends TestCase
{
    public function testOffAllowsNobody(): void
    {
        $access = $this->access(ProjectsAudience::Off);

        self::assertFalse($access->allows($this->user('ADMIN')));
        self::assertFalse($access->allows($this->user('PRO')));
        self::assertFalse($access->allowsOwner(1));
    }

    public function testEveryoneAllowsEveryAccountAndAsksNoDatabase(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('find');
        $access = $this->access(ProjectsAudience::Everyone, $users);

        self::assertTrue($access->allows($this->user('PRO')));
        self::assertTrue($access->allows($this->user('ADMIN')));
        self::assertTrue($access->allowsOwner(7));
    }

    public function testAdminsOnlyAllowsTheAdminAndNobodyElse(): void
    {
        $access = $this->access(ProjectsAudience::Admins);

        self::assertTrue($access->allows($this->user('ADMIN')));
        self::assertFalse($access->allows($this->user('PRO')));
        self::assertFalse($access->allows($this->user('BUSINESS')));
        self::assertFalse($access->allows($this->user('NEW')));
        self::assertFalse($access->allows(null));
    }

    public function testAdminsOnlyLooksTheOwnerOfAChatUp(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (int $id): ?User => match ($id) {
            1 => $this->user('ADMIN'),
            2 => $this->user('PRO'),
            default => null,
        });
        $access = $this->access(ProjectsAudience::Admins, $users);

        self::assertTrue($access->allowsOwner(1));
        self::assertFalse($access->allowsOwner(2));
        self::assertFalse($access->allowsOwner(3), 'an account that does not exist has no projects');
        self::assertFalse($access->allowsOwner(null));
    }

    public function testTheBoardNeedsBothItsSwitchAndThePerson(): void
    {
        self::assertTrue($this->access(ProjectsAudience::Admins, board: true)->allowsBoard($this->user('ADMIN')));
        self::assertFalse($this->access(ProjectsAudience::Admins, board: true)->allowsBoard($this->user('PRO')));
        self::assertFalse($this->access(ProjectsAudience::Admins, board: false)->allowsBoard($this->user('ADMIN')));
        self::assertTrue($this->access(ProjectsAudience::Everyone, board: true)->allowsBoard($this->user('PRO')));
    }

    private function user(string $level): User
    {
        return (new User())->setUserLevel($level);
    }

    private function access(ProjectsAudience $audience, ?UserRepository $users = null, bool $board = false): ProjectsAccess
    {
        $config = $this->createStub(ProjectsConfig::class);
        $config->method('audience')->willReturn($audience);
        $config->method('isEnabled')->willReturn(ProjectsAudience::Off !== $audience);
        $config->method('isBoardEnabled')->willReturn($board && ProjectsAudience::Off !== $audience);

        return new ProjectsAccess($config, $users ?? $this->createStub(UserRepository::class));
    }
}
