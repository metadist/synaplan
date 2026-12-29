<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\ChatRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Loop\ChatRunContinuation;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunFollowUp;
use App\Service\Chat\Loop\ChatRunForwarding;
use App\Service\Chat\Loop\ChatRunMemory;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunTitle;
use App\Service\Message\MessageForwardingService;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Project\Brief\ProjectBriefDispatcher;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class ChatRunDeliveryTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const NEXT_RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1Q';
    private const OWNER = 7;
    private const CHAT_ID = 11;
    private const REPLY_ID = 31;
    private const QUESTION_ID = 30;
    private const MEMBER = 8;

    /** @var list<object> */
    private array $persisted = [];

    private int $briefQueued = 0;

    private int $titled = 0;

    /** @var list<string> the text each memory step was handed */
    private array $memorySteps = [];

    private bool $linked = false;

    /** @var list<string> the text each message to the linked channel had */
    private array $forwarded = [];

    /** Whether the step after the forward fails, so that the delivery is tried again. */
    private bool $memoryFails = false;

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

    public function testARunOfSomebodyWhoWritesInTheChatAnswersThem(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER)->setAuthorId(self::MEMBER);
        $question = $this->question(self::MEMBER);

        self::assertTrue($this->delivery($row, question: $question)->deliver($this->finished(self::MEMBER, self::QUESTION_ID)));

        self::assertSame([$row], $this->persisted);
        self::assertSame('The answer.', $row->getText());
        self::assertSame([self::OWNER, self::MEMBER], [$row->getUserId(), $row->replyTo()]);
        self::assertSame('complete', $question->getStatus());
        self::assertSame([0, 1, ['The answer.']], [$this->briefQueued, $this->titled, $this->memorySteps], 'a project learns from the exchanges of its owner only');
    }

    public function testTheirAnswerIsPostedAnewWhenItsMessageIsGone(): void
    {
        $board = $this->createMock(ProjectBoardDispatcher::class);
        $board->expects(self::never())->method('afterAnswer');
        $state = $this->finished(self::MEMBER, self::QUESTION_ID);
        $state->replyMessageId = 999;

        $this->delivery($this->row(self::CHAT_ID, self::OWNER), $board, $this->question(self::MEMBER))->deliver($state);

        self::assertCount(1, $this->persisted);
        $posted = $this->persisted[0];
        self::assertInstanceOf(Message::class, $posted);
        self::assertSame(['The answer.', 'OUT', self::OWNER, self::MEMBER], [$posted->getText(), $posted->getDirection(), $posted->getUserId(), $posted->replyTo()]);
    }

    public function testTheirRunNeverWritesOverAnAnswerToTheOwner(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);

        $this->delivery($row, question: $this->question(self::MEMBER))->deliver($this->finished(self::MEMBER, self::QUESTION_ID));

        self::assertSame('Thinking...', $row->getText());
        self::assertNotContains($row, $this->persisted);
        self::assertCount(1, $this->persisted);
    }

    public function testARunPostsInSomebodyElsesChatOnlyUnderAQuestionOfItsPersonThere(): void
    {
        $elsewhere = $this->question(self::MEMBER)->setChatId(self::CHAT_ID + 1);
        foreach (['none' => null, 'of the owner' => $this->question(null), 'of another chat' => $elsewhere] as $which => $question) {
            $this->delivery($this->row(self::CHAT_ID, self::OWNER), question: $question)->deliver($this->finished(self::MEMBER, self::QUESTION_ID));

            self::assertSame([[], 0, 0, []], [$this->persisted, $this->briefQueued, $this->titled, $this->memorySteps], 'a question '.$which);
        }
    }

    public function testARunThatHasNotEndedRunsNoMemoryStep(): void
    {
        $state = new ChatRunState(self::RUN_ID, self::OWNER, self::CHAT_ID, null, 'anthropic', 'm', 'en', '', [], 1);
        $state->waitForApproval();

        self::assertFalse($this->delivery($this->row(self::CHAT_ID, self::OWNER))->deliver($state));
        self::assertSame([], $this->memorySteps);
    }

    public function testTheWholeAnswerGoesToTheLinkedChannelOnce(): void
    {
        $this->linked = true;
        $state = $this->finished();
        $state->said = 'Let me look.';
        $delivery = $this->delivery($this->row(self::CHAT_ID, self::OWNER));

        $delivery->deliver($state);
        $delivery->deliver($state);

        self::assertSame(["Let me look.\n\nThe answer."], $this->forwarded);
    }

    /** The mark of the delivery is taken back when a later step fails; the message still remembers what was sent. */
    public function testADeliveryThatIsTriedAgainForwardsNothingTwice(): void
    {
        $this->linked = true;
        $this->memoryFails = true;
        $delivery = $this->delivery($this->row(self::CHAT_ID, self::OWNER));
        try {
            $delivery->deliver($this->finished());
            self::fail('The first try fails.');
        } catch (\RuntimeException) {
        }
        $this->memoryFails = false;

        self::assertTrue($delivery->deliver($this->finished()));

        self::assertSame(['The answer.'], $this->forwarded);
    }

    public function testARunThatGoesOnForwardsOnlyWhatItAdded(): void
    {
        $this->linked = true;
        $row = $this->row(self::CHAT_ID, self::OWNER);
        $ended = $this->withoutClosingText(ChatRunEnd::NoProgress, []);
        $ended->said = 'Zürich costs 3 €.';
        $this->delivery($row)->deliver($ended);
        $next = new ChatRunState(self::NEXT_RUN_ID, self::OWNER, self::CHAT_ID, null, 'anthropic', 'm', 'en', '', [], 1);
        $next->replyMessageId = self::REPLY_ID;
        ChatRunContinuation::carry($next, $ended);
        $next->finish(ChatRunEnd::Finished, 'Bern costs 2 €.');

        $this->delivery($row)->deliver($next);

        self::assertSame("Zürich costs 3 €.\n\nBern costs 2 €.", $row->getText());
        self::assertSame(["Zürich costs 3 €.\n\n".ChatRunEnd::NoProgress->sentence('en'), 'Bern costs 2 €.'], $this->forwarded);
    }

    public function testWhatAStoppedRunHadSaidIsNotForwardedUntilItGoesOn(): void
    {
        $this->linked = true;
        $row = $this->row(self::CHAT_ID, self::OWNER);
        $stopped = $this->withoutClosingText(ChatRunEnd::StoppedByUser, []);
        $this->delivery($row)->deliver($stopped);
        self::assertSame([], $this->forwarded);

        $next = new ChatRunState(self::NEXT_RUN_ID, self::OWNER, self::CHAT_ID, null, 'anthropic', 'm', 'en', '', [], 1);
        $next->replyMessageId = self::REPLY_ID;
        ChatRunContinuation::carry($next, $stopped);
        $next->finish(ChatRunEnd::Finished, 'And a dog.');
        $this->delivery($row)->deliver($next);

        self::assertSame(["A cat.\n\nAnd a dog."], $this->forwarded, 'the channel had nothing yet, so it gets the whole answer');
    }

    public function testAChatWithoutAChannelForwardsNothingAndNotesNothing(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);

        $this->delivery($row)->deliver($this->finished());

        self::assertSame([], $this->forwarded);
        self::assertNull($row->getMeta(MessageMeta::KEY_FORWARDED));
    }

    private function finished(int $person = self::OWNER, ?int $incoming = null): ChatRunState
    {
        $state = new ChatRunState(self::RUN_ID, $person, self::CHAT_ID, $incoming, 'anthropic', 'm', 'en', '', [], 1);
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

    private function question(?int $author): Message
    {
        $question = (new Message())->setUserId(self::OWNER)->setAuthorId($author)->setChatId(self::CHAT_ID)->setDirection('IN')->setText('What changed?')->setStatus('processing');
        (new \ReflectionProperty(Message::class, 'id'))->setValue($question, self::QUESTION_ID);

        return $question;
    }

    private function delivery(Message $row, ?ProjectBoardDispatcher $board = null, ?Message $question = null): ChatRunDelivery
    {
        $chat = (new Chat())->setUserId(self::OWNER);
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, self::CHAT_ID);
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturn($chat);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(static fn (mixed $id): ?Message => match ($id) {
            self::REPLY_ID => $row,
            self::QUESTION_ID => $question,
            default => null,
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $users = $this->createStub(UserRepository::class);
        $users->method('exists')->willReturn(true);
        $em->method('getRepository')->willReturn($users);
        $clock = new MockClock();
        $brief = $this->createStub(ProjectBriefDispatcher::class);
        $brief->method('afterAnswer')->willReturnCallback(function (): void {
            ++$this->briefQueued;
        });

        $memory = $this->createStub(ChatRunMemory::class);
        $memory->method('afterAnswer')->willReturnCallback(function (ChatRunState $state, string $answer): void {
            if ($this->memoryFails) {
                throw new \RuntimeException('The queue is away.');
            }
            $this->memorySteps[] = $answer;
        });

        $title = $this->createStub(ChatRunTitle::class);
        $title->method('afterAnswer')->willReturnCallback(function (): void {
            ++$this->titled;
        });

        $channel = $this->createStub(MessageForwardingService::class);
        $channel->method('isLinked')->willReturn($this->linked);
        $channel->method('forwardIfNeeded')->willReturnCallback(function (Chat $chat, string $text): void {
            $this->forwarded[] = $text;
        });
        $followUp = new ChatRunFollowUp(new ChatRunForwarding($channel, $em, new NullLogger()), $brief, $board ?? $this->createStub(ProjectBoardDispatcher::class), $memory, $title);

        return new ChatRunDelivery(new MemoryRunKeys($clock), $chats, $messages, $this->createStub(MessageMetaRepository::class), $em, $clock, $followUp);
    }
}
