<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Processing;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\Message\ConversationSummaryService;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Tests\Support\ChatOfOnePerson;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * "Again" answers the same question anew. The answer it replaces is linked
 * as an older version only once the new one is saved, so the turn's history
 * leaves it out: shown the work as done, a model copies it instead of doing it.
 */
final class TurnHistoryAgainTest extends TestCase
{
    public function testTheReplacedAnswerIsLeftOut(): void
    {
        $history = $this->loader()->load($this->current(), [TurnHistoryLoader::AGAIN_OF => 11]);

        self::assertSame([10, 12], array_map(static fn (Message $m): ?int => $m->getId(), $history));
    }

    public function testWithoutAgainTheWholeChatStays(): void
    {
        $history = $this->loader()->load($this->current(), []);

        self::assertSame([10, 11, 12], array_map(static fn (Message $m): ?int => $m->getId(), $history));
    }

    public function testAQuestionWithThatIdIsNotDropped(): void
    {
        $history = $this->loader()->load($this->current(), [TurnHistoryLoader::AGAIN_OF => 10]);

        self::assertSame([10, 11, 12], array_map(static fn (Message $m): ?int => $m->getId(), $history), 'only an answer can be replaced');
    }

    public function testAnIdOutsideThisChatChangesNothing(): void
    {
        $history = $this->loader()->load($this->current(), [TurnHistoryLoader::AGAIN_OF => 999]);

        self::assertCount(3, $history);
    }

    private function loader(): TurnHistoryLoader
    {
        $repository = $this->createStub(MessageRepository::class);
        $repository->method('findChatHistory')->willReturn([
            $this->row(10, 'IN', 'Count the primes below 50000 and make a PDF.'),
            $this->row(11, 'OUT', 'There are 5133. The PDF is attached.'),
            $this->row(12, 'IN', 'Count the primes below 50000 and make a PDF.'),
        ]);
        $summaries = (new \ReflectionClass(ConversationSummaryService::class))->newInstanceWithoutConstructor();

        return new TurnHistoryLoader($repository, $summaries, new NullLogger(), ChatOfOnePerson::shared());
    }

    private function current(): Message
    {
        return $this->row(13, 'IN', 'Count the primes below 50000 and make a PDF.');
    }

    private function row(int $id, string $direction, string $text): Message
    {
        $message = (new Message())->setUserId(7)->setChatId(3)->setDirection($direction)->setText($text);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, $id);

        return $message;
    }
}
