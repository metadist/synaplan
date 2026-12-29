<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\Entity\Message;
use App\EventListener\ChatTurnCompletedListener;
use App\Message\PublishChatActivity;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * A watcher reloads the chat when it hears of a finished answer. It has to
 * find the answer then, so the event must not be handled before the row is
 * committed.
 */
final class ChatTurnCompletedListenerTest extends TestCase
{
    /** @var list<array{0: int, 1: int|null}> chat id and delay of each queued event */
    private array $queued = [];

    public function testAFinishedAnswerIsAnnouncedAtOnceWhenItsFlushCommittedIt(): void
    {
        $this->flush([$this->answer(41)], insideATransaction: false);

        self::assertSame([[41, null]], $this->queued);
    }

    /**
     * The flush ran inside a caller's transaction, as the widget's answer
     * store does it. Nothing is committed yet when postFlush runs.
     */
    public function testAnAnswerFlushedInsideATransactionIsAnnouncedWithADelay(): void
    {
        $this->flush([$this->answer(41)], insideATransaction: true);

        self::assertSame([[41, ChatTurnCompletedListener::OPEN_TRANSACTION_DELAY_MS]], $this->queued);
        self::assertGreaterThan(0, ChatTurnCompletedListener::OPEN_TRANSACTION_DELAY_MS);
    }

    public function testSeveralAnswersOfOneChatAreOneEvent(): void
    {
        $this->flush([$this->answer(41), $this->answer(41), $this->answer(52)], insideATransaction: false);

        self::assertSame([[41, null], [52, null]], $this->queued);
    }

    public function testARowThatIsNoFinishedAnswerStaysQuiet(): void
    {
        $this->flush([
            $this->answer(41)->setDirection('IN'),
            $this->answer(41)->setStatus('processing'),
            $this->answer(null),
            new \stdClass(),
        ], insideATransaction: true);

        self::assertSame([], $this->queued);
    }

    /**
     * @param list<object> $inserted
     */
    private function flush(array $inserted, bool $insideATransaction): void
    {
        $unit = $this->createStub(UnitOfWork::class);
        $unit->method('getScheduledEntityInsertions')->willReturn($inserted);
        $unit->method('getScheduledEntityUpdates')->willReturn([]);
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn($insideATransaction);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($unit);
        $em->method('getConnection')->willReturn($connection);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []): Envelope {
            self::assertInstanceOf(PublishChatActivity::class, $message);
            $delays = array_values(array_filter($stamps, static fn (object $stamp): bool => $stamp instanceof DelayStamp));
            $this->queued[] = [$message->getChatId(), [] === $delays ? null : $delays[0]->getDelay()];

            return new Envelope($message, $stamps);
        });

        $listener = new ChatTurnCompletedListener($bus, $this->createStub(LoggerInterface::class));
        $listener->onFlush(new OnFlushEventArgs($em));
        $listener->postFlush(new PostFlushEventArgs($em));
    }

    private function answer(?int $chatId): Message
    {
        return (new Message())->setDirection('OUT')->setStatus('complete')->setText('Answer')->setChatId($chatId);
    }
}
