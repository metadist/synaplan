<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\ReapDesktopJobsCommand;
use App\Entity\DesktopJob;
use App\Service\Desktop\DesktopJobResultNotifier;
use App\Service\Desktop\DesktopJobStore;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

final class ReapDesktopJobsCommandTest extends TestCase
{
    private DesktopJobStore&MockObject $jobStore;
    private LockFactory&MockObject $lockFactory;
    private DesktopJobResultNotifier&MockObject $notifier;

    protected function setUp(): void
    {
        $this->jobStore = $this->createMock(DesktopJobStore::class);
        $this->lockFactory = $this->createMock(LockFactory::class);
        $this->notifier = $this->createMock(DesktopJobResultNotifier::class);
    }

    public function testReaperRequeuesAndNotifiesFailedJobs(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects(self::once())->method('release');
        $this->lockFactory->expects(self::once())->method('createLock')->with('desktop-job-reaper')->willReturn($lock);

        $failed = (new DesktopJob())->setOwnerId(1)->setStatus(DesktopJob::STATUS_FAILED);
        $this->jobStore->expects(self::once())
            ->method('requeueExpiredLeases')
            ->willReturn(['requeued' => 2, 'failed' => 1, 'failedJobs' => [$failed]]);
        $this->notifier->expects(self::once())->method('notify')->with($failed);

        $tester = $this->runCommand();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Requeued 2', $tester->getDisplay());
    }

    public function testReaperSkipsWhenLockHeld(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $lock->expects(self::never())->method('release');
        $this->lockFactory->expects(self::once())->method('createLock')->with('desktop-job-reaper')->willReturn($lock);

        $this->jobStore->expects(self::never())->method('requeueExpiredLeases');
        $this->notifier->expects(self::never())->method('notify');

        $tester = $this->runCommand();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('still active', $tester->getDisplay());
    }

    private function runCommand(): CommandTester
    {
        $command = new ReapDesktopJobsCommand($this->jobStore, $this->lockFactory, $this->notifier);
        $tester = new CommandTester($command);
        $tester->execute([]);

        return $tester;
    }
}
