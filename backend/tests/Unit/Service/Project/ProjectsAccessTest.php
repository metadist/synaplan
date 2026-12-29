<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\User;
use App\Model\AccountLevel;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsAudience;
use App\Service\Project\ProjectsConfig;
use PHPUnit\Framework\TestCase;

/**
 * Who has projects. While the switch says "admins", everyone else gets what
 * "off" gives: nothing. While it says "paid", an account that pays nothing
 * gets that.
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

    public function testPaidAllowsEveryPaidPlanAndTheAdminButNoFreeAccount(): void
    {
        $access = $this->access(ProjectsAudience::Paid);

        foreach (AccountLevel::PAID as $level) {
            self::assertTrue($access->allows($this->user($level)), $level.' is a paid plan');
        }
        self::assertTrue($access->allows($this->user(AccountLevel::ADMIN)), 'an administrator has every paid feature');
        self::assertFalse($access->allows($this->user(AccountLevel::FREE)));
        self::assertFalse($access->allows($this->user(AccountLevel::ANONYMOUS)));
        self::assertFalse($access->allows(null));
    }

    public function testPaidLooksTheOwnerOfAChatUp(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (int $id): ?User => match ($id) {
            1 => $this->user('ADMIN'),
            2 => $this->user('LPRO'),
            3 => $this->user('NEW'),
            default => null,
        });
        $access = $this->access(ProjectsAudience::Paid, $users);

        self::assertTrue($access->allowsOwner(1));
        self::assertTrue($access->allowsOwner(2));
        self::assertFalse($access->allowsOwner(3));
        self::assertFalse($access->allowsOwner(4), 'an account that does not exist has no projects');
        self::assertFalse($access->allowsOwner(null));
    }

    public function testPaidIsEveryoneWhileStripeBillingIsNotSetUp(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (int $id): User => $this->user('NEW'));
        $access = $this->access(ProjectsAudience::Paid, $users, plans: $this->plans(billing: false));

        self::assertTrue($access->allows($this->user('NEW')), 'without Stripe billing every paid feature is open');
        self::assertTrue($access->allowsOwner(3));
        self::assertFalse($access->allows(null), 'still nobody without an account');
    }

    public function testTheBoardCanBeForPaidPlansWhileProjectsAreForEveryone(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (int $id): User => 1 === $id ? $this->user('CORE') : $this->user('NEW'));
        $access = $this->access(ProjectsAudience::Everyone, $users, ProjectsAudience::Paid);

        self::assertTrue($access->allows($this->user('NEW')));
        self::assertFalse($access->allowsBoard($this->user('NEW')));
        self::assertTrue($access->allowsBoard($this->user('CORE')));
        self::assertTrue($access->allowsBoardOwner(1));
        self::assertFalse($access->allowsBoardOwner(2));
    }

    public function testTheBoardHasItsOwnAudience(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (int $id): User => 1 === $id ? $this->user('ADMIN') : $this->user('PRO'));
        $forAdmins = $this->access(ProjectsAudience::Everyone, $users, ProjectsAudience::Admins);

        self::assertTrue($forAdmins->allowsBoard($this->user('ADMIN')));
        self::assertFalse($forAdmins->allowsBoard($this->user('PRO')), 'projects for everyone, the board for admins');
        self::assertFalse($forAdmins->allowsBoard(null));
        self::assertTrue($forAdmins->allowsBoardOwner(1));
        self::assertFalse($forAdmins->allowsBoardOwner(2));
        self::assertFalse($forAdmins->allowsBoardOwner(null));

        $off = $this->access(ProjectsAudience::Everyone, $users);
        self::assertFalse($off->allowsBoard($this->user('ADMIN')));
        self::assertFalse($off->allowsBoardOwner(1));

        $everyone = $this->access(ProjectsAudience::Everyone, $users, ProjectsAudience::Everyone);
        self::assertTrue($everyone->allowsBoard($this->user('PRO')));
        self::assertTrue($everyone->allowsBoardOwner(2));
    }

    public function testCalendarFilesHaveTheirOwnAudience(): void
    {
        $config = $this->createStub(ProjectsConfig::class);
        $config->method('boardAudience')->willReturn(ProjectsAudience::Everyone);
        $config->method('calendarAudience')->willReturn(ProjectsAudience::Admins);
        $config->method('isCalendarEnabled')->willReturn(true);
        $access = new ProjectsAccess($config, $this->createStub(UserRepository::class), $this->plans());

        self::assertTrue($access->calendarExists());
        self::assertTrue($access->allowsCalendar($this->user('ADMIN')));
        self::assertFalse($access->allowsCalendar($this->user('PRO')));
        self::assertFalse($access->allowsCalendar(null));
    }

    private function user(string $level): User
    {
        return (new User())->setUserLevel($level);
    }

    /** The gate of an install with Stripe billing set up, or of one without. */
    private function plans(bool $billing = true): PremiumFeatureGate
    {
        return new PremiumFeatureGate(new BillingService($billing ? 'sk_live_test' : '', new StripePriceMap($billing ? ['PRO' => 'price_1RealPro'] : [])));
    }

    private function access(ProjectsAudience $audience, ?UserRepository $users = null, ProjectsAudience $board = ProjectsAudience::Off, ?PremiumFeatureGate $plans = null): ProjectsAccess
    {
        $config = $this->createStub(ProjectsConfig::class);
        $config->method('audience')->willReturn($audience);
        $config->method('isEnabled')->willReturn(ProjectsAudience::Off !== $audience);
        $config->method('boardAudience')->willReturn($board);
        $config->method('isBoardEnabled')->willReturn(ProjectsAudience::Off !== $board);

        return new ProjectsAccess($config, $users ?? $this->createStub(UserRepository::class), $plans ?? $this->plans());
    }
}
