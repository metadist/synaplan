<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Message\RunChatUnit;
use App\Service\Chat\Loop\ChatRunCodec;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunMedia;
use App\Service\Chat\Loop\ChatRunMediaWait;
use App\Service\Chat\Loop\ChatRunMediaWake;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStatus;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Chat\Loop\MessengerChatRunUnitBus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A run that makes media goes on while it renders, waits only for what it
 * needs, never ends before its media is done, and is woken by the job.
 */
final class ChatRunMediaLoopTest extends ChatLoopCase
{
    /** Whether the played media job has ended. */
    private bool $done = false;

    /** @var list<RunChatUnit> */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tools->played[ChatRunMedia::IMAGE] = static function (ChatRunState $state): ChatToolResult {
            $state->media[] = ['job' => 'job'.\count($state->media), 'kind' => 'image', 'label' => 'a fox'];

            return ChatToolResult::text('Started a picture as m'.\count($state->media).'.');
        };
        $this->tools->played[ChatRunMedia::WAIT] = function (ChatRunState $state): ChatToolResult {
            if (!$this->done) {
                return ChatToolResult::waitsForMedia();
            }
            foreach ($state->media as $i => $entry) {
                $state->media[$i] = [...$entry, 'file' => 90 + $i, 'told' => true];
            }

            return ChatToolResult::text('Done: - m1 picture "a fox" · file_id 90');
        };
    }

    public function testAnAnswerBeforeTheMediaIsDoneWaitsForItAndThenAnswersWithTheFile(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunMedia::IMAGE, ['prompt' => 'a fox']),
            ScriptedChatRunModel::says('The picture is on its way.'),
            ScriptedChatRunModel::says('Here is your fox.'),
        ));
        $state = $this->open('Make a picture of a fox.');

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Waiting, $stored->status);
        self::assertSame(ChatRunState::WAIT_MEDIA, $stored->waitReason);
        self::assertSame([], $this->bus->queued);
        self::assertSame('waiting_for_you', $this->synced[\count($this->synced) - 1]);
        self::assertCount(2, $model->calls);

        // Not done yet: a wake does nothing and costs no model call.
        self::assertFalse($this->wake()->jobEnded($state->runId, self::USER_ID));
        self::assertCount(2, $model->calls);

        $this->done = true;
        self::assertTrue($this->wake()->jobEnded($state->runId, self::USER_ID));
        $this->forward();
        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('Here is your fox.', $stored->answer);
        self::assertContains(ChatRunEvents::RESUMED, $this->eventNames($state->runId));
        $last = $model->calls[2]['messages'];
        $note = $last[\count($last) - 1];
        self::assertSame('user', $note['role']);
        // The text before the wait was streamed and stays: the answer after it only adds.
        self::assertStringStartsWith(ChatRunStep::MEDIA_ENDED, (string) $note['content']);
        self::assertStringContainsString('file_id 90', (string) $note['content']);
        self::assertContains(['role' => 'assistant', 'content' => 'The picture is on its way.'], $last);
    }

    /** Nothing counts the files of a run: the same words many times are many pictures, and each wait is work. */
    public function testTheSameWordsManyTimesAreManyPicturesNotACircle(): void
    {
        $this->done = true;
        $script = [];
        for ($i = 0; $i < 8; ++$i) {
            $script[] = ScriptedChatRunModel::calls(ChatRunMedia::IMAGE, ['prompt' => 'a fox']);
            $script[] = ScriptedChatRunModel::calls(ChatRunMedia::WAIT, []);
        }
        $this->model(new ScriptedChatRunModel(...[...$script, ScriptedChatRunModel::says('Here are your eight foxes.')]));
        $state = $this->open('Make eight pictures of a fox.');

        $this->drain(60);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertCount(8, $stored->media);
        self::assertNotContains(ChatRunEvents::CIRCLING, $this->eventNames($state->runId));
    }

    public function testMediaTheModelWaitedForItselfDoesNotHoldTheAnswer(): void
    {
        $this->done = true;
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunMedia::IMAGE, ['prompt' => 'a fox']),
            ScriptedChatRunModel::calls(ChatRunMedia::WAIT, []),
            ScriptedChatRunModel::says('Here is your fox.'),
        ));
        $state = $this->open('Make a picture of a fox.');

        $this->drain();

        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
        self::assertCount(3, $model->calls);
    }

    /** A story written while the film renders is answer: the step list does not take it out of the answer. */
    public function testTextWrittenBesideTheWaitStaysInTheAnswer(): void
    {
        $this->done = true;
        $this->model(new ScriptedChatRunModel(
            new ChatRunReply('I start the fox.', [['id' => 'call_1', 'name' => ChatRunMedia::IMAGE, 'args' => ['prompt' => 'a fox']]], 1_000),
            new ChatRunReply('Once upon a time, a fox.', [['id' => 'call_2', 'name' => ChatRunMedia::WAIT, 'args' => []]], 1_000),
            ScriptedChatRunModel::says('Here is your fox.'),
        ));
        $state = $this->open('Make a picture of a fox and tell me a story.');

        $this->drain();

        $said = array_values(array_filter(
            $this->events->replay($state->runId, 0),
            static fn (array $record): bool => ChatRunEvents::SAID === $record['event'],
        ));
        self::assertCount(1, $said, 'only the text beside another call is a sentence between steps');
        self::assertSame('I start the fox.', $said[0]['data']['text']);
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    /** Told that the file is attached by itself, a model may have nothing left to say. */
    public function testAModelWithNothingLeftToSayAfterItsPictureEndsWithWhatItSaid(): void
    {
        $this->done = true;
        $this->model(new ScriptedChatRunModel(
            new ChatRunReply('A fox.', [['id' => 'call_1', 'name' => ChatRunMedia::IMAGE, 'args' => ['prompt' => 'a fox']]], 1_000),
            ScriptedChatRunModel::says(''),
            ScriptedChatRunModel::says(''),
        ));
        $state = $this->open('Make a picture of a fox.');

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertNull($stored->answer);
        self::assertSame('A fox.', trim(ChatRunDelivery::text($stored)));
    }

    /** The picture is the whole answer: no second paid call, no failure, nothing above it. */
    public function testAModelWithoutAWordBesideItsPictureEndsWithThePictureAlone(): void
    {
        $this->done = true;
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunMedia::IMAGE, ['prompt' => 'a fox']),
            new ChatRunReply(''),
            new ChatRunReply(''),
        ));
        $state = $this->open('Make a picture of a fox.');

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('', ChatRunDelivery::text($stored));
        self::assertCount(3, $model->calls);
    }

    public function testAPictureTheModelWaitedForItselfIsItsAnswerToo(): void
    {
        $this->done = true;
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('I start the fox.', [['id' => 'call_1', 'name' => ChatRunMedia::IMAGE, 'args' => ['prompt' => 'a fox']]], 1_000),
            ScriptedChatRunModel::calls(ChatRunMedia::WAIT, []),
            new ChatRunReply(''),
        ));
        $state = $this->open('Make a picture of a fox.');

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('I start the fox.', trim(ChatRunDelivery::text($stored)));
        self::assertCount(3, $model->calls);
    }

    /**
     * @param list<ChatRunReply> $steps
     */
    #[DataProvider('workThatNeedsWords')]
    public function testAPictureAloneIsNoAnswerWhenSomethingElseIsOpen(array $steps, ?int $fails = null, ?int $refuses = null): void
    {
        $this->tools->played[ChatRunMedia::IMAGE] = static function (ChatRunState $state) use ($refuses): ChatToolResult {
            if (\count($state->media) === $refuses) {
                return ChatToolResult::failed('Limit reached. Nothing was started.');
            }
            $state->media[] = ['job' => 'job'.\count($state->media), 'kind' => 'image', 'label' => 'a picture'];

            return ChatToolResult::text('Started a picture as m'.\count($state->media).'.');
        };
        $this->tools->played[ChatRunMedia::WAIT] = static function (ChatRunState $state) use ($fails): ChatToolResult {
            foreach ($state->media as $i => $entry) {
                $state->media[$i] = [...$entry, ...($i === $fails ? ['error' => 'Refused.'] : ['file' => 90 + $i]), 'told' => true];
            }

            return ChatToolResult::text('The list of the files.');
        };
        $this->model(new ScriptedChatRunModel(
            ...[...$steps, new ChatRunReply(''), new ChatRunReply(''), ScriptedChatRunModel::says('This is what else there is to say.')],
        ));
        $state = $this->open('Make a picture of a fox, and one thing more.');

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('This is what else there is to say.', $stored->answer);
    }

    /** @return iterable<string, array{0: list<ChatRunReply>, fails?: int, refuses?: int}> */
    public static function workThatNeedsWords(): iterable
    {
        $fox = ['id' => 'fox', 'name' => ChatRunMedia::IMAGE, 'args' => ['prompt' => 'a fox']];
        $owl = ['id' => 'owl', 'name' => ChatRunMedia::IMAGE, 'args' => ['prompt' => 'an owl']];
        $search = ['id' => 'search', 'name' => 'web_search', 'args' => ['query' => 'fox']];

        yield 'a search in the same step' => [[new ChatRunReply('', [$search, $fox], 1_000)]];
        yield 'a search in the step before' => [[new ChatRunReply('', [$search], 1_000), new ChatRunReply('', [$fox], 1_000)]];
        yield 'one of two pictures failed' => [[new ChatRunReply('', [$fox, $owl], 1_000)], 'fails' => 1];
        yield 'the second picture was never started' => [[new ChatRunReply('', [$fox, $owl], 1_000)], 'refuses' => 1];
    }

    public function testAJobOfAnotherAccountNeverWakesTheRun(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunMedia::IMAGE, ['prompt' => 'a fox']),
            ScriptedChatRunModel::says('Soon.'),
        ));
        $state = $this->open('Make a picture of a fox.');
        $this->drain();
        $this->done = true;

        self::assertFalse($this->wake()->jobEnded($state->runId, self::USER_ID + 1));
        self::assertSame(ChatRunStatus::Waiting, $this->stored($state->runId)->status);
    }

    public function testTheMediaListSurvivesTheCheckpoint(): void
    {
        $state = $this->open();
        $state->media = [['job' => 'abc', 'kind' => 'video', 'label' => 'a boat', 'file' => 4, 'told' => true], ['job' => 'x y', 'kind' => 'video', 'label' => 'bad key']];

        $decoded = (new ChatRunCodec())->decode($state->stored(1, 0, 5, null));
        self::assertInstanceOf(ChatRunState::class, $decoded);

        self::assertSame([['job' => 'abc', 'kind' => 'video', 'label' => 'a boat', 'file' => 4, 'told' => true]], $decoded->media);
    }

    private function wake(): ChatRunMediaWake
    {
        $wait = $this->createStub(ChatRunMediaWait::class);
        $wait->method('ready')->willReturnCallback(fn (ChatRunScope $scope, ChatRunState $state): bool => $this->done);
        $messenger = $this->createStub(MessageBusInterface::class);
        $messenger->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            if ($message instanceof RunChatUnit) {
                $this->messages[] = $message;
            }

            return new Envelope($message);
        });

        return new ChatRunMediaWake($this->store, $wait, $this->world, $this->handler, new MessengerChatRunUnitBus($messenger), $this->events);
    }

    private function forward(): void
    {
        foreach ($this->messages as $message) {
            $this->bus->dispatch($message->runId(), $message->unit(), $message->seq(), 0);
        }
        $this->messages = [];
    }
}
