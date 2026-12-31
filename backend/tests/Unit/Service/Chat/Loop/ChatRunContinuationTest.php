<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Run;
use App\Repository\ConfigRepository;
use App\Repository\MessageRepository;
use App\Repository\RunRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatLoopConfig;
use App\Service\Chat\Loop\ChatLoopTools;
use App\Service\Chat\Loop\ChatRunContinuation;
use App\Service\Chat\Loop\ChatRunCostGuard;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunMediaBook;
use App\Service\Chat\Loop\ChatRunModelFailed;
use App\Service\Chat\Loop\ChatRunNotContinuable;
use App\Service\Chat\Loop\ChatRunNotes;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunStarter;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatRunUnitHandler;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Chat\Loop\MessengerChatRunUnitBus;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\SharedChatTurns;
use App\Service\Project\ProjectTurnContext;
use App\Service\Run\RunCheckpointStore;
use App\Service\Run\RunIds;
use App\Service\Run\RunNotFound;
use App\Tests\Support\ChatOfOnePerson;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Keep going": a run that was stopped, was interrupted or gave up goes on
 * in a new run that starts from its transcript, notes and plan and writes
 * below what the chat message already holds. Only its starter may ask, once,
 * and only while the answer is still the end of the chat.
 */
final class ChatRunContinuationTest extends ChatLoopCase
{
    private const REPLY_ID = 31;
    private const STRANGER_ID = 8;

    /** @var array<string, Run> */
    private array $rows = [];

    /** @var array<string, string> what the reply message carries */
    private array $meta = [];
    private string $replyStatus = 'complete';
    private bool $newerMessage = false;
    /** Whom the reply message answers, when that is not the account of the chat. */
    private ?int $answers = null;
    /** Several people write in the chat, and somebody is being answered or waits for it. */
    private bool $taken = false;
    /** The person may still write there, and nobody came into the chat since the run began. */
    private bool $writes = true;
    /** @var list<array{int, bool}> whose run it was asked for, and whether that run began in a shared chat */
    private array $asked = [];

    public function testKeepGoingStartsANewRunFromWhereTheOldOneStopped(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => [['text' => 'Read the release notes', 'state' => 'in_progress']]]),
            ScriptedChatRunModel::calls('web_search', ['query' => 'release notes']),
            new ChatRunModelFailed('down'),
            new ChatRunModelFailed('down'),
            ScriptedChatRunModel::calls(ChatLoopTools::UPDATE_PLAN, ['items' => [['text' => 'Read the release notes', 'state' => 'done']]]),
            ScriptedChatRunModel::says('All done.'),
            ScriptedChatRunModel::says('The login was fixed in 4.2.'),
        ));
        $old = $this->ended('I will read the release notes.');
        self::assertSame(ChatRunEnd::ModelFailed, $old->end);

        $newId = $this->continuation()->open($old->runId, self::USER_ID);

        self::assertNotSame($old->runId, $newId);
        $new = $this->stored($newId);
        self::assertFalse($new->isTerminal());
        self::assertSame([0, 0], [$new->costMicro, $new->steps], 'The new run has a limit of its own.');
        self::assertSame(self::REPLY_ID, $new->replyMessageId);
        self::assertSame($old->plan, $new->plan);
        self::assertSame('Find what changed.', $new->notes?->goal);
        self::assertSame('I will read the release notes.', $new->said);
        self::assertSame($old->head, $new->head);
        self::assertSame(['reasoning' => true, 'reasoning_effort' => 'high'], $new->thinking, 'It thinks as much as the old one.');
        self::assertSame(ChatRunContinuation::INSTRUCTION, $new->messages[\count($new->messages) - 1]['content']);
        self::assertSame($newId, $this->meta[ChatRunDelivery::META], 'The message names the run that works on it now.');
        self::assertSame('processing', $this->replyStatus);
        self::assertSame([ChatRunEvents::STARTED, ChatRunEvents::PLAN], $this->eventNames($newId));
        self::assertSame(self::USER_ID, $this->rows[$newId]->getStartedBy());

        $this->drain(40);

        $done = $this->stored($newId);
        self::assertSame(ChatRunEnd::Finished, $done->end);
        // Below what the message already held: what the new run said, then its answer.
        self::assertSame("I will read the release notes.\n\nAll done.\n\nThe login was fixed in 4.2.", ChatRunDelivery::text($done));
        // The old transcript went along: the last call still sees the first search and its result.
        $last = $model->calls[\count($model->calls) - 1]['messages'];
        self::assertContains('web_search', array_column($last, 'name'));
    }

    public function testTheMemoryStepGoesOverOnlyFromARunThatDidNotComplete(): void
    {
        foreach ([[true, ChatRunEnd::StoppedByUser, true], [true, ChatRunEnd::ModelFailed, true], [true, ChatRunEnd::NoProgress, false], [false, ChatRunEnd::StoppedByUser, false]] as [$remembered, $end, $expected]) {
            $old = new ChatRunState(RunIds::newId($this->clock), self::USER_ID, self::CHAT_ID, 5, 'test', 'test-model', 'de', 'Base', [], 1);
            $old->remembers = $remembered;
            $old->finish($end);
            $new = new ChatRunState(RunIds::newId($this->clock), self::USER_ID, self::CHAT_ID, 5, 'test', 'test-model', 'de', 'Base', [], 1);

            ChatRunContinuation::carry($new, $old);

            self::assertSame($expected, $new->remembers, $end->value.': a completed run already learned from the message, so it is learned from once');
        }
    }

    /** Somebody else came into the chat, or the person was taken out of it. */
    public function testARunDoesNotGoOnWhereItsWorkIsNotForTheChatAnyMore(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $old = $this->ended();
        $this->writes = false;

        $this->refused($old->runId);

        self::assertSame([[self::USER_ID, false]], $this->asked);
        self::assertSame($old->runId, $this->meta[ChatRunDelivery::META]);
    }

    public function testWhatGoesOnKnowsThatItBeganInASharedChat(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $old = $this->ended(shared: true);

        $new = $this->stored($this->continuation()->open($old->runId, self::USER_ID));

        self::assertTrue($new->shared);
        self::assertSame([[self::USER_ID, true]], $this->asked);
    }

    /** It starts from the transcript the old run wrote in the project, and the chat may have left since. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testWhatGoesOnKnowsWhetherItBeganInAProject(bool $inProject): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $this->world->now = $this->scope($inProject ? new ProjectTurnContext('grp_p1', 'Kitchen', null) : null);
        $old = $this->ended();
        $this->world->now = $this->scope();

        $new = $this->stored($this->continuation()->open($old->runId, self::USER_ID));

        self::assertSame($inProject, $new->filesFirst);
    }

    public function testAnotherAccountFindsNoRunAndStartsNothing(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $old = $this->ended();

        try {
            $this->continuation()->open($old->runId, self::STRANGER_ID);
            self::fail('Another account continued the run.');
        } catch (RunNotFound) {
        }

        self::assertCount(1, $this->rows);
        self::assertSame($old->runId, $this->meta[ChatRunDelivery::META]);
        self::assertSame([], $this->bus->queued);
    }

    public function testARunThatAnsweredCannotGoOn(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::says('The login was fixed.')));
        $old = $this->ended();
        self::assertSame(ChatRunEnd::Answered, $old->end);

        $this->refused($old->runId);
    }

    public function testARunThatStillWorksCannotGoOn(): void
    {
        $this->model(new ScriptedChatRunModel());
        $state = $this->working();

        $this->refused($state->runId);
    }

    public function testItGoesOnOnlyOnce(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $old = $this->ended();
        $this->continuation()->open($old->runId, self::USER_ID);
        $this->bus->queued = [];
        $this->rows[array_key_last($this->rows)]->progress(Run::STATUS_COMPLETED, null, 1, 0, 'answered', 1);

        $this->refused($old->runId);
        self::assertCount(2, $this->rows);
    }

    public function testNotWhileAnotherRunWorksInTheChat(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $old = $this->ended();
        $busy = new Run(RunIds::newId($this->clock), Run::KIND_CHAT, self::USER_ID, ChatRunRecords::ORIGIN, 'Another question', 1);
        $busy->setStartedBy(self::USER_ID);
        $busy->setChatId(self::CHAT_ID);
        $busy->progress(Run::STATUS_RUNNING, null, 0, 0, null, 1);
        $this->rows[$busy->getUuid()] = $busy;

        $this->refused($old->runId);
    }

    public function testNotAfterThePersonSentANewMessage(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $old = $this->ended();
        $this->newerMessage = true;

        $this->refused($old->runId);
    }

    public function testNotWhenTheMessageAnswersSomebodyElseInTheChat(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $old = $this->ended();
        $this->answers = self::STRANGER_ID;

        $this->refused($old->runId);
        self::assertSame($old->runId, $this->meta[ChatRunDelivery::META]);
    }

    /** A message that came in before this answer was stored is older than it, so {@see testNotAfterThePersonSentANewMessage()} does not cover it. */
    public function testNotWhileSomebodyElseIsAnsweredInTheChat(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $old = $this->ended();
        $this->taken = true;

        $this->refused($old->runId);
        self::assertSame($old->runId, $this->meta[ChatRunDelivery::META]);
    }

    public function testNotAfterTheCheckpointIsGone(): void
    {
        $this->model(new ScriptedChatRunModel(new ChatRunModelFailed('down'), new ChatRunModelFailed('down')));
        $old = $this->ended();
        $this->clock->sleep(RunCheckpointStore::DEFAULT_RETENTION_HOURS * 3600 + 60);

        $this->refused($old->runId);
    }

    /** The mail went out, the calendar entry waited for its approval, the person pressed Stop: left out, the mail would be sent again. */
    public function testAnActionThatRanIsStillKnownWhenTheNextOneOfItsStepWasOpen(): void
    {
        $model = $this->mailThenOrder();
        $old = $this->working();
        $this->drain();
        $this->store->runs()->requestCancel($old->runId);
        $this->bus->dispatch($old->runId, ChatRunStep::UNIT, $this->stored($old->runId)->expectedSeq(), 0);
        $this->drain();
        self::assertSame(ChatRunEnd::StoppedByUser, $this->stored($old->runId)->end);

        $this->continuation()->open($old->runId, self::USER_ID);
        $this->drain(40);

        self::assertSame(['mail' => 'Sent to Ada.', 'order' => ChatRunContinuation::NOT_CARRIED_OUT], $this->results($model->calls[1]['messages']));
    }

    /** Only the call the worker was lost in may have been carried out; the one behind it had not begun. */
    public function testAfterALostWorkerOnlyTheCallItWasLostInIsUnknown(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('', [['id' => 'mail', 'name' => 'send_mail', 'args' => []], ['id' => 'entry', 'name' => 'create_event', 'args' => []]], 1_000),
            ScriptedChatRunModel::says('Both are done.'),
        ));
        $this->tools->played['send_mail'] = static fn (): never => throw new \LogicException('The worker died.');
        $old = $this->working();
        $this->drain(1);
        $unit = $this->bus->queued[0];
        try {
            $this->drain();
            self::fail('The worker did not die.');
        } catch (\LogicException) {
        }
        // The person stops the run that hangs, and its unit is delivered once more.
        $this->store->runs()->requestCancel($old->runId);
        $this->clock->sleep(ChatRunUnitHandler::LEASE_MS / 1000 + 1);
        $this->bus->dispatch($unit['runId'], $unit['unit'], $unit['seq'], 0);
        $this->drain();
        self::assertSame(ChatRunEnd::StoppedByUser, $this->stored($old->runId)->end);

        $this->continuation()->open($old->runId, self::USER_ID);
        $this->drain(40);

        self::assertSame(['mail' => ChatToolResult::UNKNOWN, 'entry' => ChatRunContinuation::NOT_CARRIED_OUT], $this->results($model->calls[1]['messages']));
        self::assertCount(1, $this->tools->runs);
    }

    /** The transcript names them, so the new run waits for the ones still being made and says which were stopped. */
    public function testTheNewRunKnowsTheMediaOfTheOldOne(): void
    {
        $old = $this->working();
        $media = [['job' => 'job1', 'kind' => 'video', 'label' => 'a sailing boat']];
        $old->media = $media;
        $new = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::USER_ID, self::CHAT_ID, 5, 'test', 'test-model', 'de', 'Base', [], 1);

        ChatRunContinuation::carry($new, $old);

        self::assertSame($media, $new->media);
        self::assertSame([0], ChatRunMediaBook::untold($new));
    }

    public function testEveryCallOfTheLastStepHasOneResultRightBehindIt(): void
    {
        $state = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::USER_ID, self::CHAT_ID, 5, 'test', 'test-model', 'de', 'Base', [
            ['role' => 'user', 'content' => 'What changed?'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'a', 'type' => 'function', 'function' => ['name' => 'web_search', 'arguments' => '{}']]]],
            ['role' => 'tool', 'tool_call_id' => 'a', 'name' => 'web_search', 'content' => 'Three links.'],
            ['role' => 'assistant', 'content' => 'Two more.', 'tool_calls' => [
                ['id' => 'b', 'type' => 'function', 'function' => ['name' => 'web_search', 'arguments' => '{}']],
                ['id' => 'c', 'type' => 'function', 'function' => ['name' => 'web_fetch', 'arguments' => '{}']],
            ]],
            ['role' => 'tool', 'tool_call_id' => 'b', 'name' => 'web_search', 'content' => 'One link.'],
            ['role' => 'user', 'content' => ChatRunCostGuard::NEARLY_USED],
        ], 1);
        $state->head = 1;
        $state->began = 'c';
        $state->finish(ChatRunEnd::WorkerLost);

        $transcript = ChatRunContinuation::transcript($state);

        self::assertSame(['user', 'assistant', 'tool', 'assistant', 'tool', 'tool', 'user'], array_column($transcript, 'role'));
        self::assertSame(['role' => 'tool', 'tool_call_id' => 'c', 'name' => 'web_fetch', 'content' => ChatToolResult::UNKNOWN], $transcript[5]);
        self::assertSame(ChatRunContinuation::INSTRUCTION, $transcript[6]['content']);
    }

    /** The budget may be topped up by then, and the new run is told again when it is not. */
    public function testTheNoteThatTheBudgetRunsOutStaysBehind(): void
    {
        $state = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::USER_ID, self::CHAT_ID, 5, 'test', 'test-model', 'de', 'Base', [
            ['role' => 'user', 'content' => 'What changed?'],
            ['role' => 'user', 'content' => ChatRunCostGuard::NEARLY_USED],
        ], 1);
        $state->head = 1;
        $state->finish(ChatRunEnd::StoppedByUser);

        self::assertSame(['What changed?', ChatRunContinuation::INSTRUCTION], array_column(ChatRunContinuation::transcript($state), 'content'));
    }

    public function testARunThatGaveUpIsToldToTryDifferentlyAndKeepsItsAnswer(): void
    {
        $state = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::USER_ID, self::CHAT_ID, 5, 'test', 'test-model', 'de', 'Base', [
            ['role' => 'user', 'content' => 'What changed?'],
        ], 1);
        $state->head = 1;
        $state->said = 'Looking.';
        $state->finish(ChatRunEnd::Circling, 'I was going in circles. So far: nothing.');

        $transcript = ChatRunContinuation::transcript($state);

        self::assertSame(['role' => 'assistant', 'content' => 'I was going in circles. So far: nothing.'], $transcript[1]);
        self::assertSame(ChatRunContinuation::INSTRUCTION.ChatRunContinuation::DIFFERENTLY, $transcript[2]['content']);
        self::assertSame("Looking.\n\nI was going in circles. So far: nothing.", ChatRunDelivery::kept($state));
    }

    public function testAnInterruptedRunKeepsWhatItSaidWithoutTheSentenceForWhyItEnded(): void
    {
        $state = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::USER_ID, self::CHAT_ID, 5, 'test', 'test-model', 'de', 'Base', [], 1);
        $state->said = 'Looking.';
        $state->finish(ChatRunEnd::WorkerLost);

        self::assertSame('Looking.', ChatRunDelivery::kept($state));
        self::assertNotSame('Looking.', ChatRunDelivery::text($state));
    }

    public function testTheButtonIsOfferedOnlyForEndsThatCanGoOnAndWhileTheCheckpointIsKept(): void
    {
        $now = 1_000_000;
        foreach (['stopped_by_user', 'worker_lost', 'model_failed', 'circling', 'no_progress', 'context_full'] as $reason) {
            self::assertTrue(ChatRunContinuation::offered($reason, $now - 60, true, $now), $reason);
        }
        foreach (['answered', 'finished', 'finish_fallback', 'cost_limit', 'payer_empty', 'budget_used', 'loop_off', 'account_gone', 'chat_gone', 'chat_shared', null, 'nonsense'] as $reason) {
            self::assertFalse(ChatRunContinuation::offered($reason, $now - 60, true, $now), (string) $reason);
        }
        self::assertFalse(ChatRunContinuation::offered('stopped_by_user', $now - 60, false, $now), 'Without its message there is nothing to go on in.');
        self::assertFalse(ChatRunContinuation::offered('stopped_by_user', null, true, $now));
        self::assertFalse(ChatRunContinuation::offered('stopped_by_user', $now - RunCheckpointStore::DEFAULT_RETENTION_HOURS * 3600, true, $now), 'The checkpoint is gone.');
    }

    /** A run whose first step sends a mail and places an order that waits for its approval. */
    private function mailThenOrder(): ScriptedChatRunModel
    {
        $model = $this->model(new ScriptedChatRunModel(
            new ChatRunReply('', [['id' => 'mail', 'name' => 'send_mail', 'args' => []], ['id' => 'order', 'name' => 'custom:order', 'args' => []]], 1_000),
            ScriptedChatRunModel::says('Both are done.'),
        ));
        $this->tools->results['send_mail'] = 'Sent to Ada.';

        return $model;
    }

    /**
     * @param list<array<string, mixed>> $messages
     *
     * @return array<string, string> what the model is told of each call, by call id
     */
    private function results(array $messages): array
    {
        return array_column(array_filter($messages, static fn (array $message): bool => 'tool' === $message['role']), 'content', 'tool_call_id');
    }

    private function refused(string $runId): void
    {
        $before = \count($this->rows);
        try {
            $this->continuation()->open($runId, self::USER_ID);
            self::fail('The run went on.');
        } catch (ChatRunNotContinuable) {
        }
        self::assertCount($before, $this->rows, 'A refused request starts no run.');
    }

    /** A run with a reply message, drained until it ended. */
    private function ended(string $said = '', bool $shared = false): ChatRunState
    {
        $state = $this->working($said, $shared);
        $this->drain(40);

        return $this->stored($state->runId);
    }

    private function working(string $said = '', bool $shared = false): ChatRunState
    {
        $state = new ChatRunState(RunIds::newId($this->clock), self::USER_ID, self::CHAT_ID, 5, 'test', 'test-model', 'de', 'Base', [['role' => 'user', 'content' => 'What changed?']], $this->clock->now()->getTimestamp());
        $state->head = 1;
        $state->replyMessageId = self::REPLY_ID;
        $state->said = $said;
        $state->notes = new ChatRunNotes('Find what changed.');
        $state->thinking = ['reasoning' => true, 'reasoning_effort' => 'high'];
        $state->shared = $shared;
        $this->store->runs()->open($state);
        $this->bus->dispatch($state->runId, ChatRunStep::UNIT, 1, 0);
        $row = new Run($state->runId, Run::KIND_CHAT, self::USER_ID, ChatRunRecords::ORIGIN, 'What changed?', 1);
        $row->setStartedBy(self::USER_ID);
        $row->setChatId(self::CHAT_ID);
        $row->progress(Run::STATUS_COMPLETED, null, 1, 0, null, 1);
        $this->rows[$state->runId] = $row;
        $this->meta[ChatRunDelivery::META] = $state->runId;

        return $state;
    }

    private function continuation(): ChatRunContinuation
    {
        $runs = $this->createStub(RunRepository::class);
        $runs->method('save')->willReturnCallback(function (Run $run): void {
            $this->rows[$run->getUuid()] = $run;
        });
        $runs->method('findOneByUuid')->willReturnCallback(fn (string $id): ?Run => $this->rows[$id] ?? null);
        $runs->method('chatsWithChatRunsIn')->willReturnCallback(function (int $userId, array $statuses): array {
            $out = [];
            foreach ($this->rows as $row) {
                if ($row->getStartedBy() === $userId && \in_array($row->getStatus(), $statuses, true)) {
                    $out[] = ['chatId' => (int) $row->getChatId(), 'status' => $row->getStatus(), 'waitReason' => $row->getWaitReason()];
                }
            }

            return $out;
        });
        $reply = $this->createStub(Message::class);
        $reply->method('getId')->willReturn(self::REPLY_ID);
        $reply->method('getChatId')->willReturn(self::CHAT_ID);
        $reply->method('getChat')->willReturn($this->createStub(Chat::class));
        $reply->method('getUserId')->willReturn(self::USER_ID);
        $reply->method('getDirection')->willReturn('OUT');
        (new \ReflectionProperty(Message::class, 'authorId'))->setValue($reply, $this->answers);
        $reply->method('getMeta')->willReturnCallback(fn (string $key): ?string => $this->meta[$key] ?? null);
        $reply->method('setMeta')->willReturnCallback(function (string $key, string $value) use ($reply): Message {
            $this->meta[$key] = $value;

            return $reply;
        });
        $reply->method('setStatus')->willReturnCallback(function (string $status) use ($reply): Message {
            $this->replyStatus = $status;

            return $reply;
        });
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(static fn (mixed $id): ?Message => self::REPLY_ID === $id ? $reply : null);
        $messages->method('hasInboundAfter')->willReturnCallback(fn (): bool => $this->newerMessage);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->bus->dispatch($message->runId(), $message->unit(), $message->seq(), 0);

            return new Envelope($message);
        });
        $records = new ChatRunRecords($runs, $this->clock, $this->createStub(IncognitoSessions::class), ChatOfOnePerson::writers());
        $starter = new ChatRunStarter($this->store, new MessengerChatRunUnitBus($bus), $records, $this->events, new ChatLoopConfig($this->createStub(ConfigRepository::class), '1'), $this->clock, $this->keys, new NullLogger());

        $turns = $this->createStub(SharedChatTurns::class);
        $turns->method('mayGoOn')->willReturnCallback(fn (): bool => !$this->taken);

        $writers = $this->createStub(ChatWriters::class);
        $writers->method('mayGoOn')->willReturnCallback(function (?Chat $chat, int $personId, bool $begunShared): bool {
            $this->asked[] = [$personId, $begunShared];

            return $this->writes;
        });

        return new ChatRunContinuation($this->store, $records, $starter, $runs, $messages, $writers, $turns);
    }
}
