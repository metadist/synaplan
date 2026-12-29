<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\ReadProjectFileForBoard;
use App\MessageHandler\ReadProjectFileForBoardHandler;
use App\Service\Project\Board\ProjectBoardFileDispatcher;
use App\Service\Project\Board\ProjectBoardFileReader;
use App\Service\Project\Board\ProjectBoardFileReading;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The files of one project are read one after the other.
 */
final class ReadProjectFileForBoardHandlerTest extends TestCase
{
    /** @return iterable<string, array{ProjectBoardFileReading, int, ?array{?ProjectBoardFileReading, int, int}}> */
    public static function readings(): iterable
    {
        yield 'read to its end' => [ProjectBoardFileReading::Done, 0, null];
        yield 'no budget' => [ProjectBoardFileReading::NoBudget, 3, [ProjectBoardFileReading::NoBudget, 0, 21_600_000]];
        yield 'no room' => [ProjectBoardFileReading::Full, 0, [ProjectBoardFileReading::Full, 0, 21_600_000]];
        yield 'no answer, the first time' => [ProjectBoardFileReading::NoAnswer, 0, [null, 1, 30_000]];
        yield 'no answer, the fourth time' => [ProjectBoardFileReading::NoAnswer, 3, [ProjectBoardFileReading::NoAnswer, 4, 240_000]];
        yield 'no answer, the last time' => [ProjectBoardFileReading::NoAnswer, 19, [ProjectBoardFileReading::NoAnswer, 20, 21_600_000]];
    }

    /** @param array{?ProjectBoardFileReading, int, int}|null $again */
    #[DataProvider('readings')]
    public function testAFileThatWasNotReadToItsEndComesBack(ProjectBoardFileReading $reading, int $before, ?array $again): void
    {
        $store = new InMemoryStore();
        $message = new ReadProjectFileForBoard(1, 2, $before, 50);
        $queue = $this->createMock(ProjectBoardFileDispatcher::class);
        $queue->expects(self::never())->method('giveUp');
        $queue->expects(self::exactly(null === $again ? 0 : 1))->method('again')->with($message, ...($again ?? []));

        $this->handler($this->reading($reading), $store, $queue)($message);

        self::assertTrue((new LockFactory($store))->createLock(ReadProjectFileForBoardHandler::LOCK_PREFIX.'1')->acquire(), 'the project is free again');
    }

    public function testAFileNoModelAnswersForDaysIsLeftUntilTheProjectIsOpened(): void
    {
        $message = new ReadProjectFileForBoard(1, 2, 20, 50);
        $queue = $this->createMock(ProjectBoardFileDispatcher::class);
        $queue->expects(self::once())->method('giveUp')->with($message);
        $queue->expects(self::never())->method('again');

        $this->handler($this->reading(ProjectBoardFileReading::NoAnswer), new InMemoryStore(), $queue)($message);
    }

    public function testAMessageANewerOneTookOverFromReadsNothing(): void
    {
        $reader = $this->createMock(ProjectBoardFileReader::class);
        $reader->expects(self::never())->method('read');
        $queue = $this->createMock(ProjectBoardFileDispatcher::class);
        $queue->method('isSuperseded')->willReturn(true);
        $queue->expects(self::never())->method('again');

        $this->handler($reader, new InMemoryStore(), $queue)(new ReadProjectFileForBoard(1, 2, 0, 50));
    }

    public function testAFileWhoseTurnHasNotComeGoesBackIntoTheQueue(): void
    {
        $store = new InMemoryStore();
        $held = (new LockFactory($store))->createLock(ReadProjectFileForBoardHandler::LOCK_PREFIX.'1');
        self::assertTrue($held->acquire());
        $reader = $this->createMock(ProjectBoardFileReader::class);
        $reader->expects(self::never())->method('read');
        $message = new ReadProjectFileForBoard(1, 2);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')
            ->with($message, self::callback(static fn (array $stamps): bool => $stamps[0] instanceof DelayStamp && $stamps[0]->getDelay() > 0))
            ->willReturn(new Envelope($message));

        $this->handler($reader, $store, $this->createStub(ProjectBoardFileDispatcher::class), $bus)($message);
    }

    private function reading(ProjectBoardFileReading $reading): ProjectBoardFileReader
    {
        $reader = $this->createMock(ProjectBoardFileReader::class);
        $reader->expects(self::once())->method('read')->with(1, 2)->willReturn($reading);

        return $reader;
    }

    private function handler(ProjectBoardFileReader $reader, InMemoryStore $store, ProjectBoardFileDispatcher $queue, ?MessageBusInterface $bus = null): ReadProjectFileForBoardHandler
    {
        return new ReadProjectFileForBoardHandler($reader, new LockFactory($store), $queue, $bus ?? $this->createStub(MessageBusInterface::class), new NullLogger());
    }
}
