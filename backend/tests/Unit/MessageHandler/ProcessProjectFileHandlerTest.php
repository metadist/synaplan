<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\ProcessProjectFile;
use App\MessageHandler\ProcessProjectFileHandler;
use App\Service\Project\File\ProjectFileUnit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * One worker at a time per project file.
 */
final class ProcessProjectFileHandlerTest extends TestCase
{
    public function testTheUnitRunsAndTheFileIsFreeAgain(): void
    {
        $store = new InMemoryStore();
        $unit = $this->createMock(ProjectFileUnit::class);
        $unit->expects(self::once())->method('run')->with(1, 2);

        (new ProcessProjectFileHandler($unit, new LockFactory($store)))(new ProcessProjectFile(1, 2));

        self::assertTrue((new LockFactory($store))->createLock(ProcessProjectFileHandler::LOCK_PREFIX.'2')->acquire());
    }

    public function testAFileAnotherWorkerHoldsIsLeftAlone(): void
    {
        $store = new InMemoryStore();
        $held = (new LockFactory($store))->createLock(ProcessProjectFileHandler::LOCK_PREFIX.'2');
        self::assertTrue($held->acquire());
        $unit = $this->createMock(ProjectFileUnit::class);
        $unit->expects(self::never())->method('run');

        (new ProcessProjectFileHandler($unit, new LockFactory($store)))(new ProcessProjectFile(1, 2));
    }

    public function testAUnitThatThrowsStillFreesTheFile(): void
    {
        $store = new InMemoryStore();
        $unit = $this->createStub(ProjectFileUnit::class);
        $unit->method('run')->willThrowException(new \RuntimeException('down'));

        try {
            (new ProcessProjectFileHandler($unit, new LockFactory($store)))(new ProcessProjectFile(1, 2));
            self::fail('the error passes through');
        } catch (\RuntimeException) {
        }

        self::assertTrue((new LockFactory($store))->createLock(ProcessProjectFileHandler::LOCK_PREFIX.'2')->acquire());
    }
}
