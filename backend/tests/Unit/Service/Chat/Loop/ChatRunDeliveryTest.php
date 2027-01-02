<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Message\ForwardRunAnswerCommand;
use App\Repository\ChatRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Loop\ChatRunContinuation;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunFollowUp;
use App\Service\Chat\Loop\ChatRunForwarding;
use App\Service\Chat\Loop\ChatRunMemory;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunTitle;
use App\Service\Message\MessageForwardingService;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Project\Brief\ProjectBriefDispatcher;
use App\Service\Run\RunKeyspace;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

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

    /** @var list<ForwardRunAnswerCommand> */
    private array $forwarded = [];

    private bool $queueFails = false;

    private MockClock $clock;

    private MemoryRunKeys $keys;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
    }

    public function testTheAnswerGoesIntoTheMessageTheTurnWrote(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);

        self::assertTrue($this->delivery($row)->deliver($this->finished()));

        self::assertSame([$row], $this->persisted);
        self::assertSame('The answer.', $row->getText());
        self::assertSame('complete', $row->getStatus());
        self::assertSame(self::RUN_ID, $row->getMeta(ChatRunDelivery::META));
    }

    /** A delivery may come late and a second time, when the first one never said that it was done. */
    public function testALateDeliveryLeavesTheAnswerOfTheRunThatWentOnAlone(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);
        $row->setText('The answer of the next run.')->setMeta(ChatRunDelivery::META, self::startedAt('7'));

        $this->delivery($row)->deliver($this->finished());

        self::assertSame('The answer of the next run.', $row->getText());
        self::assertSame([], $this->persisted);
    }

    /** "Keep going" opens the new run before the message names it; the answer must not wait for that name. */
    public function testARunThatGoesOnPostsWhileTheMessageStillNamesTheOneBefore(): void
    {
        $row = $this->row(self::CHAT_ID, self::OWNER);
        $row->setMeta(ChatRunDelivery::META, self::startedAt('0'));

        $this->delivery($row)->deliver($this->finished());

        self::assertSame('The answer.', $row->getText());
        self::assertSame(self::RUN_ID, $row->getMeta(ChatRunDelivery::META));
    }

    public function testNothingIsLeftToPostOnceTheAnswerIsThere(): void
    {
        $delivery = $this->delivery($this->row(self::CHAT_ID, self::OWNER));
        $state = $this->finished();

        self::assertFalse($delivery->isDone($state));
        $delivery->deliver($state);
        self::assertTrue($delivery->isDone($state));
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

    /** The model is not asked to say it, so the sentence comes whatever the answer says. */
    public function testAFileThatWasBuiltAnewIsNamedUnderTheAnswer(): void
    {
        $state = $this->finished();
        $state->said = 'The answer.';
        $state->changed = [
            5 => ['to' => 12, 'step' => 4],
            6 => ['to' => 7, 'step' => 2],
            8 => ['to' => 9, 'step' => 3],
            10 => ['to' => 11, 'step' => 3],
        ];
        // File 5 was changed twice: first into 6, which was built anew and is 7 now, then into 12.
        $state->builtAnew = [6 => "My_*offer*\n.docx", 9 => 'thrown-away.docx'];
        $state->made = [7, 11, 12];

        $rest = ChatRunDelivery::rest($state);

        self::assertStringStartsWith("\n\nNote: “My\\_\\*offer\\* .docx” had to be built anew for this change.", $rest);
        self::assertSame(1, substr_count($rest, 'Note:'), 'neither a copy nobody gets nor one that kept everything');
    }

    public function testARunThatGoesOnStillNamesTheFileBuiltAnewBefore(): void
    {
        $old = $this->finished();
        $old->changed = [5 => ['to' => 6, 'step' => 1]];
        $old->builtAnew = [6 => 'Offer.docx'];
        $old->made = [6];
        $next = new ChatRunState(self::NEXT_RUN_ID, self::OWNER, self::CHAT_ID, null, 'anthropic', 'm', 'de', '', [], 1);
        ChatRunContinuation::carry($next, $old);
        $next->finish(ChatRunEnd::Finished, 'Fertig.');

        self::assertStringContainsString('„Offer.docx“ musste für diese Änderung neu aufgebaut werden.', ChatRunDelivery::text($next));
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

    /** Two writers of the same message and chat lock each other out, and the page shows an error under a stored answer. */
    public function testTheStreamWaitsUntilTheWorkerHasPostedAndNoLonger(): void
    {
        $delivery = $this->delivery($this->row(self::CHAT_ID, self::OWNER));
        $worker = $this->workerAtIt($delivery);
        $this->keys->whileAwaiting = static fn (): mixed => $worker->resume();
        $started = $this->clock->now();

        $delivery->deliverOrAwait($this->finished());

        self::assertTrue($worker->isTerminated(), 'the stream goes on once the worker has posted');
        self::assertTrue($delivery->isDone($this->finished()));
        self::assertCount(1, $this->persisted, 'the stream does not post what the worker posted');
        self::assertLessThan(0.1, (float) $this->clock->now()->format('U.u') - (float) $started->format('U.u'), 'the post wakes the stream');
    }

    public function testThePostShowsNoReaderAnEvent(): void
    {
        $delivery = $this->delivery($this->row(self::CHAT_ID, self::OWNER));
        $events = new ChatRunEvents($this->keys);
        $ended = $events->last(self::RUN_ID);

        $delivery->deliver($this->finished());

        self::assertSame($ended + 1, $events->last(self::RUN_ID));
        self::assertSame([], $events->replay(self::RUN_ID, $ended));
    }

    public function testTheStreamPostsTheAnswerWhenTheWorkerFailsAtIt(): void
    {
        $delivery = $this->delivery($this->row(self::CHAT_ID, self::OWNER));
        $worker = $this->workerAtIt($delivery);
        $this->keys->whileAwaiting = static function () use ($worker): void {
            try {
                $worker->throw(new \RuntimeException('The database ended the transaction.'));
            } catch (\RuntimeException) {
            }
        };
        $posted = \count($this->persisted);

        $delivery->deliverOrAwait($this->finished());

        self::assertCount($posted + 1, $this->persisted);
        self::assertTrue($delivery->isDone($this->finished()));
    }

    public function testTheStreamDoesNotWaitLongForAWorkerThatDiedAtIt(): void
    {
        $delivery = $this->delivery($this->row(self::CHAT_ID, self::OWNER));
        $worker = $this->workerAtIt($delivery);
        $started = $this->clock->now()->getTimestamp();

        $delivery->deliverOrAwait($this->finished());

        self::assertFalse($worker->isTerminated());
        self::assertSame(3, $this->clock->now()->getTimestamp() - $started);
        self::assertFalse($delivery->isDone($this->finished()));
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
        $board->expects(self::once())->method('afterAnswer')->with(self::isInstanceOf(Chat::class), self::OWNER, '- time (What time on Friday?): 10:00');

        self::assertTrue($this->delivery($this->row(self::CHAT_ID, self::OWNER), $board)->deliver($state));
    }

    public function testAnAnswerWithoutACardHandsTheBoardNothingMore(): void
    {
        $board = $this->createMock(ProjectBoardDispatcher::class);
        $board->expects(self::once())->method('afterAnswer')->with(self::isInstanceOf(Chat::class), self::OWNER, '');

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
        self::assertSame([0, 1, ['The answer.']], [$this->briefQueued, $this->titled, $this->memorySteps], 'the brief learns from the exchanges of the owner only');
    }

    public function testTheirAnswerIsPostedAnewWhenItsMessageIsGone(): void
    {
        $board = $this->createMock(ProjectBoardDispatcher::class);
        $board->expects(self::once())->method('afterAnswer')->with(self::isInstanceOf(Chat::class), self::MEMBER, '');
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

    /** Sending takes seconds, and the page waits for the run to be settled: the delivery only queues it. */
    public function testTheWholeAnswerIsQueuedForTheLinkedChannelOnce(): void
    {
        $this->linked = true;
        $state = $this->finished();
        $state->said = 'Let me look.';
        $delivery = $this->delivery($this->row(self::CHAT_ID, self::OWNER));

        $delivery->deliver($state);
        $delivery->deliver($state);

        $text = "Let me look.\n\nThe answer.";
        self::assertEquals([new ForwardRunAnswerCommand(self::RUN_ID, self::REPLY_ID, $text, mb_strlen($text))], $this->forwarded);
    }

    /** What a run that goes on starts with is what the channel had: the next run sends the rest. */
    public function testTheJobSaysWhereARunThatGoesOnStarts(): void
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

        [$first, $second] = $this->forwarded;
        self::assertSame("Zürich costs 3 €.\n\n".ChatRunEnd::NoProgress->sentence('en'), $first->text);
        self::assertSame("\n\nBern costs 2 €.", mb_substr($second->text, $first->goesOn));
    }

    public function testWhatAStoppedRunHadSaidIsNotForwarded(): void
    {
        $this->linked = true;

        $this->delivery($this->row(self::CHAT_ID, self::OWNER))->deliver($this->withoutClosingText(ChatRunEnd::StoppedByUser, []));

        self::assertSame([], $this->forwarded);
    }

    public function testAnAnswerThatCannotBeQueuedIsStillPosted(): void
    {
        $this->linked = true;
        $this->queueFails = true;
        $row = $this->row(self::CHAT_ID, self::OWNER);
        $delivery = $this->delivery($row);

        self::assertTrue($delivery->deliver($this->finished()));
        self::assertFalse($delivery->deliver($this->finished()));
        self::assertSame('The answer.', $row->getText());
    }

    public function testAChatWithoutAChannelForwardsNothing(): void
    {
        $this->delivery($this->row(self::CHAT_ID, self::OWNER))->deliver($this->finished());

        self::assertSame([], $this->forwarded);
    }

    /** The id of a run started long before ('0') or long after ('7') the one under test. */
    private static function startedAt(string $first): string
    {
        return $first.str_repeat('0', 25);
    }

    /**
     * A worker in the middle of posting the run's answer: its write to the database is on the way.
     *
     * @return \Fiber<null, mixed, bool, mixed>
     */
    private function workerAtIt(ChatRunDelivery $delivery): \Fiber
    {
        $worker = new \Fiber(fn (): bool => $delivery->deliver($this->finished()));
        $worker->start();
        self::assertTrue($worker->isSuspended());

        return $worker;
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
        $this->keys = new MemoryRunKeys($this->clock);
        $this->keys->set(RunKeyspace::runs()->state(self::RUN_ID), '{}', null);
        (new ChatRunEvents($this->keys))->append(self::RUN_ID, ChatRunEvents::ENDED);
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
        $em->method('flush')->willReturnCallback(static function (): void {
            // Only a worker of workerAtIt() runs in a fiber.
            null === \Fiber::getCurrent() || \Fiber::suspend();
        });
        $users = $this->createStub(UserRepository::class);
        $users->method('exists')->willReturn(true);
        $em->method('getRepository')->willReturn($users);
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

        $channel = $this->createStub(MessageForwardingService::class);
        $channel->method('isLinked')->willReturn($this->linked);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (ForwardRunAnswerCommand $command): Envelope {
            if ($this->queueFails) {
                throw new TransportException('The queue is away.');
            }
            $this->forwarded[] = $command;

            return new Envelope($command);
        });
        $followUp = new ChatRunFollowUp(new ChatRunForwarding($channel, $bus, new NullLogger()), $brief, $board ?? $this->createStub(ProjectBoardDispatcher::class), $memory, $title);

        return new ChatRunDelivery($this->keys, $chats, $messages, $this->createStub(MessageMetaRepository::class), $em, $this->clock, $followUp, new ChatRunEvents($this->keys));
    }
}
