<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Repository\ChatRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunMemory;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunTitle;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Project\Brief\ProjectBriefDispatcher;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ChatRunDeliveryTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const OWNER = 7;
    private const CHAT_ID = 11;
    private const REPLY_ID = 31;

    /** @var list<object> */
    private array $persisted = [];

    private int $briefQueued = 0;

    private int $titled = 0;

    /** @var list<string> the text each memory step was handed */
    private array $memorySteps = [];

    public function testTheAnswerGoesIntoTheMessageTheTurnWrote(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);

        self::assertTrue($this->delivery($row)->deliver($this->finished()));

        self::assertSame([$row], $this->persisted);
        self::assertSame('The answer.', $row->getText());
        self::assertSame('complete', $row->getStatus());
        self::assertSame(self::RUN_ID, $row->getMeta(ChatRunDelivery::META));
    }

    public function testAMessageOfAnotherChatOrPersonIsNeverWritten(): void
    {
        foreach ([$this->row(self::CHAT_ID + 1, self::OWNER), $this->row(self::CHAT_ID, self::OWNER + 1)] as $foreign) {
            $this->persisted = [];

            $this->delivery($foreign)->deliver($this->finished());

            self::assertSame('Thinking...', $foreign->getText());
            self::assertCount(1, $this->persisted);
            self::assertNotContains($foreign, $this->persisted);
        }
    }

    public function testTheStoredTextStartsWithWhatThePersonAlreadySaw(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);
        $state = $this->finished();
        $state->said = "Let me look.\n\nThe answer.";

        $this->delivery($row)->deliver($state);

        self::assertSame("Let me look.\n\nThe answer.", $row->getText(), 'the streamed answer is not repeated');
    }

    public function testTheCheckNoteClosesTheStoredTextAndIsAllThatIsLeftToStream(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);
        $state = $this->finished();
        $state->said = 'The answer.';
        $state->note = "---\n\nNot backed:\n\n- One.";

        $this->delivery($row)->deliver($state);

        self::assertSame("The answer.\n\n---\n\nNot backed:\n\n- One.", $row->getText());
        self::assertSame("\n\n---\n\nNot backed:\n\n- One.", ChatRunDelivery::rest($state));
    }

    public function testARunStoppedAfterItSpokeKeepsItsTextAndAddsNothing(): void
    {
        $state = new ChatRunState(self::RUN_ID, self::OWNER, self::CHAT_ID, null, 'anthropic', 'm', 'en', '', [], 1);
        $state->said = 'Half an answer';
        $state->finish(ChatRunEnd::StoppedByUser);

        self::assertSame('Half an answer', ChatRunDelivery::text($state));
        self::assertSame('', ChatRunDelivery::rest($state));
    }

    public function testARunStoppedBeforeItSpokeSaysNothing(): void
    {
        $state = new ChatRunState(self::RUN_ID, self::OWNER, self::CHAT_ID, null, 'anthropic', 'm', 'de', '', [], 1);
        $state->finish(ChatRunEnd::StoppedByUser);

        self::assertSame('', ChatRunDelivery::text($state));
        self::assertSame('', ChatRunEnd::StoppedByUser->sentence('de'));
    }

    public function testARunThatAnsweredWithAFinishedFileKeepsItsTextAndAddsNothing(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);
        $state = $this->withoutClosingText(ChatRunEnd::Answered, [
            ['job' => 'job1', 'kind' => 'image', 'label' => 'a dog', 'error' => 'It was stopped.'],
            ['job' => 'job2', 'kind' => 'image', 'label' => 'a cat', 'file' => 90],
        ]);

        $this->delivery($row)->deliver($state);

        self::assertSame('A cat.', $row->getText());
        self::assertSame('', ChatRunDelivery::rest($state));
        self::assertSame(['A cat.'], $this->memorySteps, 'the memory step reads what was posted');
    }

    /**
     * @param list<array{job: string, kind: string, label: string, file?: int, error?: string}> $media
     */
    #[DataProvider('runsWithoutAnAnswer')]
    public function testARunWithNothingToShowForItSaysThatItStopped(ChatRunEnd $end, array $media): void
    {
        $state = $this->withoutClosingText($end, $media);

        self::assertSame("A cat.\n\n".ChatRunEnd::NoProgress->sentence('en'), ChatRunDelivery::text($state));
        self::assertSame("\n\n".ChatRunEnd::NoProgress->sentence('en'), ChatRunDelivery::rest($state));
    }

    /** @return iterable<string, array{ChatRunEnd, list<array{job: string, kind: string, label: string, file?: int, error?: string}>}> */
    public static function runsWithoutAnAnswer(): iterable
    {
        yield 'answered, no media' => [ChatRunEnd::Answered, []];
        yield 'answered, the media failed' => [ChatRunEnd::Answered, [['job' => 'job1', 'kind' => 'image', 'label' => 'a cat', 'error' => 'It was stopped.']]];
        yield 'no progress, with a finished file' => [ChatRunEnd::NoProgress, [['job' => 'job1', 'kind' => 'image', 'label' => 'a cat', 'file' => 90]]];
    }

    public function testTheAnswerIsPostedOnce(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);
        $delivery = $this->delivery($row);

        self::assertTrue($delivery->deliver($this->finished()));
        self::assertFalse($delivery->deliver($this->finished()));
        self::assertCount(1, $this->persisted);
        self::assertSame(1, $this->briefQueued, 'the posted answer queues the project brief once');
        self::assertSame(1, $this->titled, 'the posted answer names the chat once');
        self::assertSame(['The answer.'], $this->memorySteps, 'and the memory step once, with what was posted');
    }

    public function testTheBoardReadsTheAnswerWithWhatThePersonAnsweredOnTheCard(): void
    {
        $questions = ChatRunQuestions::parse(['questions' => [['id' => 'time', 'text' => 'What time on Friday?', 'options' => ['9:00', '10:00']]]]);
        self::assertNotNull($questions);
        $answers = ChatRunQuestions::accept($questions, [['id' => 'time', 'option' => 1]]);
        self::assertNotNull($answers);
        $state = $this->finished();
        $state->messages[] = ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => ChatRunQuestions::NAME, 'content' => ChatRunQuestions::result($questions, $answers)];
        $board = $this->createMock(ProjectBoardDispatcher::class);
        $board->expects(self::once())->method('afterAnswer')->with(self::isInstanceOf(Chat::class), '- time (What time on Friday?): 10:00');

        self::assertTrue($this->delivery($this->row(self::CHAT_ID, self::OWNER), $board)->deliver($state));
    }

    public function testAnAnswerWithoutACardHandsTheBoardNothingMore(): void
    {
        $board = $this->createMock(ProjectBoardDispatcher::class);
        $board->expects(self::once())->method('afterAnswer')->with(self::isInstanceOf(Chat::class), '');

        self::assertTrue($this->delivery($this->row(self::CHAT_ID, self::OWNER), $board)->deliver($this->finished()));
    }

    public function testARunThatHasNotEndedRunsNoMemoryStep(): void
    {
        $state = new ChatRunState(self::RUN_ID, self::OWNER, self::CHAT_ID, null, 'anthropic', 'm', 'en', '', [], 1);
        $state->waitForApproval();

        self::assertFalse($this->delivery($this->row(self::CHAT_ID, self::OWNER))->deliver($state));
        self::assertSame([], $this->memorySteps);
    }

    private function finished(): ChatRunState
    {
        $state = new ChatRunState(self::RUN_ID, self::OWNER, self::CHAT_ID, null, 'anthropic', 'm', 'en', '', [], 1);
        $state->replyMessageId = self::REPLY_ID;
        $state->finish(ChatRunEnd::Finished, 'The answer.');

        return $state;
    }

    /**
     * A run that spoke once and ended without a closing text.
     *
     * @param list<array{job: string, kind: string, label: string, file?: int, error?: string}> $media
     */
    private function withoutClosingText(ChatRunEnd $end, array $media): ChatRunState
    {
        $state = new ChatRunState(self::RUN_ID, self::OWNER, self::CHAT_ID, null, 'openai', 'm', 'en', '', [], 1);
        $state->replyMessageId = self::REPLY_ID;
        $state->said = 'A cat.';
        $state->media = $media;
        $state->finish($end, '');

        return $state;
    }

    private function row(int $chatId, int $userId): Message
    {
        $row = (new Message())->setUserId($userId)->setChatId($chatId)->setDirection('OUT')->setText('Thinking...')->setStatus('processing');
        (new \ReflectionProperty(Message::class, 'id'))->setValue($row, self::REPLY_ID);

        return $row;
    }

    private function delivery(Message $row, ?ProjectBoardDispatcher $board = null): ChatRunDelivery
    {
        $chat = (new Chat())->setUserId(self::OWNER);
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, self::CHAT_ID);
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturn($chat);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(static fn (mixed $id): ?Message => self::REPLY_ID === $id ? $row : null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $clock = new MockClock();
        $brief = $this->createStub(ProjectBriefDispatcher::class);
        $brief->method('afterAnswer')->willReturnCallback(function (): void {
            ++$this->briefQueued;
        });

        $memory = $this->createStub(ChatRunMemory::class);
        $memory->method('afterAnswer')->willReturnCallback(function (ChatRunState $state, string $answer): void {
            $this->memorySteps[] = $answer;
        });

        $title = $this->createStub(ChatRunTitle::class);
        $title->method('afterAnswer')->willReturnCallback(function (): void {
            ++$this->titled;
        });

        return new ChatRunDelivery(new MemoryRunKeys($clock), $chats, $messages, $this->createStub(MessageMetaRepository::class), $em, $clock, $brief, $memory, $board ?? $this->createStub(ProjectBoardDispatcher::class), $title);
    }
}
