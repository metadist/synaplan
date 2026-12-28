<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Message;
use App\Message\ExtractMemoriesCommand;
use App\Repository\MessageRepository;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunMemory;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Memory\MemoryExtractionDispatcher;
use App\Service\Memory\PendingMemoryExtraction;
use App\Service\Message\PerfPipelineFlag;
use App\Service\Project\ProjectMemoryWall;
use App\Tests\Support\ProjectWallStub;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A run learns memories the way a chat turn does: after its answer, from the
 * person's message and the messages before it, never by the model's own
 * hand (§0 #200, ledger row 22).
 */
final class ChatRunMemoryTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const OWNER = 7;
    private const CHAT_ID = 11;
    private const INCOMING = 5;

    /** @var list<ExtractMemoriesCommand> */
    private array $queued = [];

    public function testAnAnsweredRunQueuesTheMemoryJobForThePersonsMessage(): void
    {
        $this->memory()->afterAnswer($this->ended(ChatRunEnd::Finished), 'Noted: you live in Bonn.');

        self::assertCount(1, $this->queued);
        $job = $this->queued[0];
        self::assertSame(self::INCOMING, $job->getMessageId());
        self::assertSame(self::OWNER, $job->getUserId());
        self::assertSame('Noted: you live in Bonn.', $job->getAiResponse());
        self::assertSame(
            [['role' => 'user', 'content' => 'I moved last week.'], ['role' => 'assistant', 'content' => 'Where to?']],
            $job->getThreadSnapshot(),
            'only what was written before the run\'s message: a later message is a turn of its own',
        );
    }

    public function testAFailingReadQueuesNothingAndDoesNotFailTheDelivery(): void
    {
        $this->memory(failToRead: true)->afterAnswer($this->ended(ChatRunEnd::Finished), 'The answer.');

        self::assertSame([], $this->queued, 'the answer is posted already; a second delivery must not post it again');
    }

    public function testATurnThatSaidNoLearnsNothing(): void
    {
        $state = $this->ended(ChatRunEnd::Finished);
        $state->remembers = false;

        $this->memory()->afterAnswer($state, 'The answer.');

        self::assertSame([], $this->queued);
    }

    #[TestWith([ChatRunEnd::StoppedByUser])]
    #[TestWith([ChatRunEnd::ModelFailed])]
    #[TestWith([ChatRunEnd::BudgetUsed])]
    #[TestWith([ChatRunEnd::WorkerLost])]
    #[TestWith([ChatRunEnd::LoopOff])]
    public function testARunThatDidNotCompleteLearnsNothing(ChatRunEnd $end): void
    {
        $this->memory()->afterAnswer($this->ended($end), '');

        self::assertSame([], $this->queued);
    }

    public function testAMessageOfAnotherChatOrPersonIsNeverRead(): void
    {
        foreach ([[self::CHAT_ID + 1, self::OWNER, 'IN'], [self::CHAT_ID, self::OWNER + 1, 'IN'], [self::CHAT_ID, self::OWNER, 'OUT']] as [$chatId, $userId, $direction]) {
            $this->memory($this->message(self::INCOMING, 'I live in Bonn.', 300, $chatId, $userId, $direction))->afterAnswer($this->ended(ChatRunEnd::Finished), 'The answer.');
        }
        // In their own chat, but somebody else wrote it.
        $this->memory($this->message(self::INCOMING, 'I live in Bonn.', 300)->setAuthorId(self::OWNER + 1))->afterAnswer($this->ended(ChatRunEnd::Finished), 'The answer.');

        self::assertSame([], $this->queued);
    }

    public function testAProjectChatKeepsPersonalMemoryClosed(): void
    {
        $this->memory(wall: ProjectWallStub::closed())->afterAnswer($this->ended(ChatRunEnd::Finished), 'The answer.');

        self::assertSame([], $this->queued);
    }

    private function ended(ChatRunEnd $end): ChatRunState
    {
        $state = new ChatRunState(self::RUN_ID, self::OWNER, self::CHAT_ID, self::INCOMING, 'anthropic', 'm', 'en', '', [], 1);
        $state->remembers = true;
        $state->finish($end, ChatRunEnd::Finished === $end ? 'The answer.' : null);

        return $state;
    }

    private function memory(?Message $incoming = null, ?ProjectMemoryWall $wall = null, bool $failToRead = false): ChatRunMemory
    {
        $incoming ??= $this->message(self::INCOMING, 'I live in Bonn now.', 300);
        $earlier = [
            $this->message(3, 'I moved last week.', 100),
            $this->message(4, 'Where to?', 200, direction: 'OUT'),
        ];
        $later = $this->message(6, 'And my cat is called Mia.', 400);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(static function (mixed $id) use ($incoming, $failToRead): ?Message {
            if ($failToRead) {
                throw new \RuntimeException('The database went away.');
            }

            return self::INCOMING === $id ? $incoming : null;
        });
        // The repository cuts at the run's message before its caps; without the cut a later message would come back too.
        $messages->method('findChatHistory')->willReturnCallback(
            static fn (int $userId, int $chatId, int $max = 30, int $chars = 15000, ?int $exclude = null, ?Message $before = null): array => $before === $incoming ? $earlier : [...$earlier, $incoming, $later],
        );

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $command): Envelope {
            self::assertInstanceOf(ExtractMemoriesCommand::class, $command);
            $this->queued[] = $command;

            return new Envelope($command);
        });
        $perf = $this->createStub(PerfPipelineFlag::class);
        $perf->method('isEnabled')->willReturn(true);

        return new ChatRunMemory($messages, new PendingMemoryExtraction(
            new MemoryExtractionDispatcher($bus, new NullLogger()),
            $perf,
            new NullLogger(),
            $wall ?? ProjectWallStub::open(),
        ), new NullLogger());
    }

    private function message(int $id, string $text, int $at, int $chatId = self::CHAT_ID, int $userId = self::OWNER, string $direction = 'IN'): Message
    {
        $message = (new Message())->setUserId($userId)->setChatId($chatId)->setDirection($direction)->setText($text)->setUnixTimestamp($at);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, $id);

        return $message;
    }
}
