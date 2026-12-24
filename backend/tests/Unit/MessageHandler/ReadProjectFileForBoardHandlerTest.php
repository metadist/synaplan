<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\ReadProjectFileForBoard;
use App\MessageHandler\ReadProjectFileForBoardHandler;
use App\Service\Project\Board\ProjectBoardFileReader;
use PHPUnit\Framework\TestCase;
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
    public function testAFailedCallReachesTheQueueAndFreesTheProject(): void
    {
        $store = new InMemoryStore();
        $reader = $this->createMock(ProjectBoardFileReader::class);
        $reader->expects(self::once())->method('read')->with(1, 2)->willThrowException(new \RuntimeException('no answer'));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        try {
            (new ReadProjectFileForBoardHandler($reader, new LockFactory($store), $bus))(new ReadProjectFileForBoard(1, 2));
            self::fail('the error passes through');
        } catch (\RuntimeException) {
        }

        self::assertTrue((new LockFactory($store))->createLock(ReadProjectFileForBoardHandler::LOCK_PREFIX.'1')->acquire());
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

        (new ReadProjectFileForBoardHandler($reader, new LockFactory($store), $bus))($message);
    }
}
