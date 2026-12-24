<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\ReadProjectFileForBoard;
use App\MessageHandler\ReadProjectFileForBoardHandler;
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
    /** @return iterable<string, array{ProjectBoardFileReading, int, ?int, int}> */
    public static function readings(): iterable
    {
        yield 'read to its end' => [ProjectBoardFileReading::Done, 0, null, 0];
        yield 'no budget or no room' => [ProjectBoardFileReading::Waits, 3, 21_600_000, 0];
        yield 'no answer, the first time' => [ProjectBoardFileReading::Failed, 0, 30_000, 1];
        yield 'no answer, the fourth time' => [ProjectBoardFileReading::Failed, 3, 240_000, 4];
        yield 'no answer, the last time' => [ProjectBoardFileReading::Failed, 19, 21_600_000, 20];
        yield 'no answer for days' => [ProjectBoardFileReading::Failed, 20, null, 0];
    }

    #[DataProvider('readings')]
    public function testAFileThatWasNotReadToItsEndComesBack(ProjectBoardFileReading $reading, int $before, ?int $delay, int $after): void
    {
        $store = new InMemoryStore();
        $reader = $this->createMock(ProjectBoardFileReader::class);
        $reader->expects(self::once())->method('read')->with(1, 2)->willReturn($reading);
        $sent = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message, array $stamps) use (&$sent): Envelope {
            $sent[] = [$message, $stamps[0]->getDelay()];

            return new Envelope($message);
        });

        (new ReadProjectFileForBoardHandler($reader, new LockFactory($store), $bus, new NullLogger()))(new ReadProjectFileForBoard(1, 2, $before));

        self::assertEquals(null === $delay ? [] : [[new ReadProjectFileForBoard(1, 2, $after), $delay]], $sent);
        self::assertTrue((new LockFactory($store))->createLock(ReadProjectFileForBoardHandler::LOCK_PREFIX.'1')->acquire(), 'the project is free again');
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

        (new ReadProjectFileForBoardHandler($reader, new LockFactory($store), $bus, new NullLogger()))($message);
    }
}
