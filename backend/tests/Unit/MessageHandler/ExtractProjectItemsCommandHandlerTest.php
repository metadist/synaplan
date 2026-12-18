<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\ExtractProjectItemsCommand;
use App\MessageHandler\ExtractProjectItemsCommandHandler;
use App\Service\Project\Board\ProjectBoardExtractor;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class ExtractProjectItemsCommandHandlerTest extends TestCase
{
    public function testTheExchangeIsReadUnderTheChatsLockAndTheLockIsFreedAfter(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $extractor = $this->createMock(ProjectBoardExtractor::class);
        $extractor->expects(self::once())->method('afterAnswer')->with(7, 3)->willReturnCallback(static function () use ($locks): array {
            self::assertFalse($locks->createLock('project-board-chat-7')->acquire(), 'a second job of this chat waits');
            self::assertTrue($locks->createLock('project-board-chat-8')->acquire(), 'another chat does not');

            return [];
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new ExtractProjectItemsCommandHandler($extractor, $locks, $logger))(new ExtractProjectItemsCommand(7, 3));

        self::assertTrue($locks->createLock('project-board-chat-7')->acquire());
    }

    public function testAFailureIsLoggedWithoutTheMessageAndNotRetried(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $extractor = $this->createStub(ProjectBoardExtractor::class);
        $extractor->method('afterAnswer')->willThrowException(new \RuntimeException('The database went away.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), ['chat_id' => 7, 'error' => 'The database went away.']);

        (new ExtractProjectItemsCommandHandler($extractor, $locks, $logger))(new ExtractProjectItemsCommand(7, 3));

        self::assertTrue($locks->createLock('project-board-chat-7')->acquire(), 'the lock is freed, so the next answer is read');
    }
}
