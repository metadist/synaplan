<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask;

use App\Entity\Message;
use App\Service\Multitask\InProgressTurnResolver;
use App\Service\Multitask\TaskPlanStore;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class InProgressTurnResolverTest extends TestCase
{
    private TaskPlanStore&MockObject $store;
    private InProgressTurnResolver $resolver;

    protected function setUp(): void
    {
        $this->store = $this->createMock(TaskPlanStore::class);
        $this->resolver = new InProgressTurnResolver($this->store);
    }

    public function testReturnsNullForNoMessage(): void
    {
        self::assertNull($this->resolver->resolve([]));
    }

    public function testReturnsNullWhenNewestMessageIsAssistantReply(): void
    {
        // An OUT tail means the turn already completed — nothing in progress.
        $this->store->expects(self::never())->method('loadCards');

        self::assertNull($this->resolver->resolve([$this->message('OUT', 'complete', 10)]));
    }

    public function testReturnsNullWhenInboundMessageIsNotProcessing(): void
    {
        $this->store->expects(self::never())->method('loadCards');

        self::assertNull($this->resolver->resolve([$this->message('IN', 'complete', 10)]));
    }

    public function testReturnsNullWhenNoCardsPersistedYet(): void
    {
        $this->store->method('loadCards')->willReturn([]);

        self::assertNull($this->resolver->resolve([$this->message('IN', 'processing', 10)]));
    }

    public function testBuildsPayloadPickingFirstTextCardAsReplyNode(): void
    {
        $cards = [
            ['nodeId' => 'n1', 'capability' => 'image_generation', 'kind' => 'image', 'state' => 'running'],
            ['nodeId' => 'n2', 'capability' => 'chat', 'kind' => 'text', 'state' => 'running'],
        ];
        $this->store->method('loadCards')->with(10)->willReturn($cards);

        $result = $this->resolver->resolve([$this->message('IN', 'processing', 10)]);

        self::assertNotNull($result);
        self::assertSame('n2', $result['reply_node']);
        self::assertSame($cards, $result['cards']);
    }

    public function testFallsBackToFirstCardWhenNoTextCard(): void
    {
        $cards = [
            ['nodeId' => 'n1', 'capability' => 'image_generation', 'kind' => 'image', 'state' => 'running'],
        ];
        $this->store->method('loadCards')->willReturn($cards);

        $result = $this->resolver->resolve([$this->message('IN', 'processing', 10)]);

        self::assertNotNull($result);
        self::assertSame('n1', $result['reply_node']);
    }

    /** A chat several people write in: whoever writes next waits, and may take that back or be removed. */
    public function testFindsTheRunningTurnBehindMessagesThatAreNotAnswered(): void
    {
        $this->store->method('loadCards')->with(10)->willReturn([['nodeId' => 'n1', 'capability' => 'chat', 'kind' => 'text', 'state' => 'running']]);
        $behind = array_map(
            fn (string $status, int $id): Message => $this->message('IN', $status, $id)->setMeta('shared', '1'),
            ['waiting', 'cancelled', 'unanswered'],
            [11, 12, 13],
        );

        $result = $this->resolver->resolve([$this->message('IN', 'complete', 9), $this->message('IN', 'processing', 10), ...$behind]);

        self::assertSame(10, $result['questionId'] ?? null);
    }

    /** What people say to each other while an answer is written is stored as complete and does not hide it. */
    public function testFindsTheRunningTurnBehindWhatPeopleSaidToEachOther(): void
    {
        $this->store->method('loadCards')->with(10)->willReturn([['nodeId' => 'n1', 'capability' => 'chat', 'kind' => 'text', 'state' => 'running']]);
        $talk = $this->message('IN', 'complete', 11)->setMeta('shared', '1')->setMeta('among_people', '1');

        self::assertSame(10, $this->resolver->resolve([$this->message('IN', 'processing', 10), $talk])['questionId'] ?? null);
        self::assertNull($this->resolver->resolve([$this->message('IN', 'processing', 10), $this->message('IN', 'complete', 11)->setMeta('shared', '1')]));
    }

    /** An ordinary chat: a question that never ended does not come back once a later one was stopped. */
    public function testAStoppedMessageOfAnOrdinaryChatIsTheEnd(): void
    {
        $this->store->expects(self::never())->method('loadCards');

        self::assertNull($this->resolver->resolve([$this->message('IN', 'processing', 10), $this->message('IN', 'cancelled', 11)]));
    }

    private function message(string $direction, string $status, int $id): Message
    {
        $message = new Message();
        $message->setDirection($direction);
        $message->setStatus($status);

        // Message::getId() has no setter — assign the persisted id via reflection
        // to simulate a message that has already been flushed.
        $ref = new \ReflectionProperty(Message::class, 'id');
        $ref->setValue($message, $id);

        return $message;
    }
}
