<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatRunCodec;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunFileTools;
use App\Service\Chat\Loop\ChatRunNotes;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStatus;
use App\Service\Chat\Loop\ConnectedToolCatalog;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ChatRunCodecTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';

    public function testAStoredRunReadsBackTheSame(): void
    {
        $state = new ChatRunState(self::RUN_ID, 7, 11, 5, 'anthropic', 'claude-sonnet-5-5', 'de', 'Base prompt', [['role' => 'user', 'content' => 'Hallo ü']], 100);
        $state->pending = [['id' => 'c1', 'name' => 'custom:order', 'args' => ['n' => 2], 'approval' => 77, 'decision' => ChatRunState::DECISION_APPROVED]];
        $state->began = 'c1';
        $state->lastApproval = 77;
        $state->plan = [['text' => 'Search', 'state' => ChatRunState::PLAN_DONE]];
        $state->reads = ['r:abc' => 0];
        $state->mode = ChatRunState::MODE_FINISH;
        $state->steps = 3;
        $state->costMicro = 4_200;
        $state->nudges = 1;
        $state->modelFailures = 1;
        $state->retried = true;
        $state->remembers = true;
        $state->filesFirst = true;
        $state->replyMessageId = 31;
        $state->opened = ['notion-search', 'custom_order'];
        $state->analyzed = [4711, 4712];
        $state->made = [91, 92];
        $state->changed = [91 => ['to' => 92, 'step' => 3], 93 => ['to' => 94, 'step' => 3]];
        $state->builtAnew = [94 => 'Offer.docx'];
        $state->rebuilt = ['Plan.docx'];
        $state->said = "Let me look.\n\nFound it.";
        $state->note = "---\n\nNot backed.";
        $state->waitForApproval();

        $read = (new ChatRunCodec())->decode($state->stored(4, 3, 200, 9_999));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame([7, 11, 5, 'anthropic', 'claude-sonnet-5-5', 'de', 'Base prompt'], [$read->userId, $read->chatId, $read->incomingMessageId, $read->provider, $read->model, $read->locale, $read->basePrompt]);
        self::assertSame($state->messages, $read->messages);
        self::assertSame($state->pending, $read->pending);
        self::assertSame(['c1', 77], [$read->began, $read->lastApproval]);
        self::assertSame($state->plan, $read->plan);
        self::assertSame($state->reads, $read->reads);
        self::assertSame(ChatRunStatus::Waiting, $read->status);
        self::assertSame(ChatRunState::WAIT_APPROVAL, $read->waitReason);
        self::assertSame([ChatRunState::MODE_FINISH, 3, 4_200, 1, 1], [$read->mode, $read->steps, $read->costMicro, $read->nudges, $read->modelFailures]);
        self::assertTrue($read->retried);
        self::assertTrue($read->remembers, 'the memory step survives a wait for approval');
        self::assertTrue($read->filesFirst, 'and so does the project the run worked in');
        self::assertSame(31, $read->replyMessageId);
        self::assertSame(['notion-search', 'custom_order'], $read->opened);
        self::assertSame([4711, 4712], $read->analyzed);
        self::assertSame([91, 92], $read->made);
        self::assertSame($state->changed, $read->changed);
        self::assertSame([94 => 'Offer.docx'], $read->builtAnew);
        self::assertSame(['Plan.docx'], $read->rebuilt);
        self::assertSame("Let me look.\n\nFound it.", $read->said);
        self::assertSame("---\n\nNot backed.", $read->note);
        self::assertSame([4, 3, 200, 9_999], [$read->expectedSeq(), $read->checkpointSeq(), $read->updatedAt(), $read->expiresAt()]);
    }

    /** Such a run may have asked for an approval already, and nobody knows which: none of them may pass for a new one. */
    public function testARunStoredBeforeItsLastApprovalWasKeptTakesNoneForNew(): void
    {
        $stored = json_decode((new ChatRunState(self::RUN_ID, 7, 11, null, null, null, 'en', '', [], 1))->stored(2, 1, 5, null), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(0, $stored['lastApproval']);
        unset($stored['lastApproval'], $stored['began']);

        $read = (new ChatRunCodec())->decode(json_encode($stored, \JSON_THROW_ON_ERROR));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame(\PHP_INT_MAX, $read->lastApproval);
        self::assertNull($read->began);
    }

    public function testAFinishedRunKeepsItsEndAndAnswer(): void
    {
        $state = new ChatRunState(self::RUN_ID, 7, 11, null, null, null, 'en', '', [], 1);
        $state->finish(ChatRunEnd::Finished, 'The answer.');

        $read = (new ChatRunCodec())->decode($state->stored(2, 1, 5, null));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame(ChatRunEnd::Finished, $read->end);
        self::assertSame('The answer.', $read->answer);
        self::assertNull($read->note, 'a run that was not checked yet is checked once it ends');
        self::assertTrue($read->isTerminal());
        self::assertNull($read->incomingMessageId);
        self::assertNull($read->replyMessageId);
    }

    public function testAWrapUpAndTheCircleCountersSurviveACheckpoint(): void
    {
        $state = new ChatRunState(self::RUN_ID, 7, 11, null, null, null, 'en', '', [], 1);
        $state->mode = ChatRunState::MODE_WRAP_UP;
        $state->wrapUp = ChatRunEnd::Circling;
        $state->dearestMicro = 20_000;
        $state->lastCallMicro = 12_000;
        $state->lastCallChars = 4_321;
        $state->lastPromptTokens = 987;
        $state->budgetNudged = true;
        $state->stall = ['calls' => ['c:x' => ['tool' => 'web_search', 'n' => 2]], 'seen' => ['o:y' => true], 'stale' => 4, 'errors' => 1, 'nudged' => true, 'found' => false, 'ran' => false];

        $read = (new ChatRunCodec())->decode($state->stored(2, 1, 5, null));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame([ChatRunState::MODE_WRAP_UP, ChatRunEnd::Circling, 20_000], [$read->mode, $read->wrapUp, $read->dearestMicro]);
        self::assertSame($state->stall, $read->stall);
        self::assertSame([12_000, 4_321, 987, true], [$read->lastCallMicro, $read->lastCallChars, $read->lastPromptTokens, $read->budgetNudged]);
    }

    public function testAStoredWrapUpThatIsNoWrapUpReasonIsDropped(): void
    {
        $state = new ChatRunState(self::RUN_ID, 7, 11, null, null, null, 'en', '', [], 1);
        $stored = json_decode($state->stored(1, 0, 5, null), true);
        $stored['wrapUp'] = 'answered';
        $stored['stall'] = ['calls' => ['c:x' => ['tool' => 1, 'n' => 'many']], 'seen' => [3], 'stale' => -2];

        $read = (new ChatRunCodec())->decode((string) json_encode($stored));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertNull($read->wrapUp);
        self::assertSame([[], [], 0], [$read->stall['calls'], $read->stall['seen'], $read->stall['stale']]);
    }

    /** Its last call was waiting for a worker while the server was updated. */
    public function testARunThatWasToFinishAsJsonAsksInTheFormThereIsNow(): void
    {
        $state = new ChatRunState(self::RUN_ID, 7, 11, null, null, null, 'en', '', [], 1);
        $stored = json_decode($state->stored(1, 0, 5, null), true);
        $stored['mode'] = 'finish_json';

        $read = (new ChatRunCodec())->decode((string) json_encode($stored));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame(ChatRunState::MODE_FINISH, $read->mode);
    }

    public function testDeeplyNestedToolArgumentsDoNotLoseTheRun(): void
    {
        $args = ['leaf' => true];
        for ($i = 0; $i < 80; ++$i) {
            $args = ['n' => $args];
        }
        $state = new ChatRunState(self::RUN_ID, 7, 11, null, null, null, 'en', '', [], 1);
        $state->pending = [['id' => 'c1', 'name' => 'mcp_deep', 'args' => $args]];

        $read = (new ChatRunCodec())->decode($state->stored(1, 0, 5, null));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame($state->pending, $read->pending);
    }

    public function testAnotherKindOfRunIsRefused(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new ChatRunCodec())->decode('{"kind":"research","runId":"'.self::RUN_ID.'"}');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function broken(): iterable
    {
        yield 'not json' => ['{'];
        yield 'bad run id' => ['{"kind":"chat","runId":"../../x","userId":7,"chatId":11,"status":"running","messages":[],"basePrompt":"","locale":"en"}'];
        yield 'no owner' => ['{"kind":"chat","runId":"'.self::RUN_ID.'","userId":0,"chatId":11,"status":"running","messages":[],"basePrompt":"","locale":"en"}'];
        yield 'unknown status' => ['{"kind":"chat","runId":"'.self::RUN_ID.'","userId":7,"chatId":11,"status":"approved","messages":[],"basePrompt":"","locale":"en"}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('broken')]
    public function testABrokenChatRunCountsAsNoRun(string $stored): void
    {
        self::assertNull((new ChatRunCodec())->decode($stored));
    }

    public function testForgedPendingDecisionsAreDropped(): void
    {
        $stored = '{"kind":"chat","runId":"'.self::RUN_ID.'","userId":7,"chatId":11,"status":"running","messages":[],"basePrompt":"","locale":"en",'
            .'"pending":[{"id":"c1","name":"custom:order","args":{},"approval":"77","decision":"yes"}]}';

        $read = (new ChatRunCodec())->decode($stored);

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame([['id' => 'c1', 'name' => 'custom:order', 'args' => []]], $read->pending);
    }

    public function testForgedOpenedToolsAreDroppedAndCapped(): void
    {
        $names = array_map(static fn (int $i): string => 'tool_'.$i, range(1, 12));
        $stored = json_encode(['kind' => 'chat', 'runId' => self::RUN_ID, 'userId' => 7, 'chatId' => 11, 'status' => 'running', 'messages' => [], 'basePrompt' => '', 'locale' => 'en',
            'opened' => ['bad name', ['x'], 'tool_1', 'tool_1', ...$names]], \JSON_THROW_ON_ERROR);

        $read = (new ChatRunCodec())->decode($stored);

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame(\array_slice($names, 0, ConnectedToolCatalog::MAX_OPEN), $read->opened);
    }

    public function testAnIncognitoRunKeepsItsSessionAndShownFilesButNoChat(): void
    {
        $hash = str_repeat('b', 64);
        $state = new ChatRunState(self::RUN_ID, 7, 0, null, null, null, 'en', '', [], 1);
        $state->incognito = $hash;
        $state->shown = [41, 42];
        $state->typed = ['Logo: https://example.com/a.png'];
        $state->startedAt = 1_797_000_000;

        $read = (new ChatRunCodec())->decode($state->stored(1, 0, 5, null));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame($hash, $read->incognito);
        self::assertSame([41, 42], $read->shown);
        self::assertSame(['Logo: https://example.com/a.png'], $read->typed);
        self::assertSame(1_797_000_000, $read->startedAt);
        self::assertSame(0, $read->chatId);
        self::assertSame(IncognitoSessions::LIFETIME_SECONDS, $read->lifetimeSeconds());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnIncognitoRunKeepsItsUseSavedSwitch(bool $on): void
    {
        $state = new ChatRunState(self::RUN_ID, 7, 0, null, null, null, 'en', '', [], 1);
        $state->incognito = str_repeat('b', 64);
        $state->savedContext = $on;

        $read = (new ChatRunCodec())->decode($state->stored(1, 0, 5, null));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame($on, $read->savedContext);
    }

    public function testARunStoredWithoutTheSwitchReadsNothingSaved(): void
    {
        $base = ['kind' => 'chat', 'runId' => self::RUN_ID, 'userId' => 7, 'status' => 'running', 'messages' => [], 'basePrompt' => '', 'locale' => 'en'];

        $older = (new ChatRunCodec())->decode(json_encode([...$base, 'chatId' => 0, 'incognito' => str_repeat('b', 64)], \JSON_THROW_ON_ERROR));
        $chat = (new ChatRunCodec())->decode(json_encode([...$base, 'chatId' => 11, 'savedContext' => true], \JSON_THROW_ON_ERROR));

        self::assertInstanceOf(ChatRunState::class, $older);
        self::assertInstanceOf(ChatRunState::class, $chat);
        self::assertFalse($older->savedContext, 'an incognito run from before the switch was carried read nothing saved');
        self::assertFalse($chat->savedContext, 'only an incognito run has the switch');
    }

    /** The words are the ones the releases 6.3.0 to 6.4.3 stored, so they stand here in full. */
    #[TestWith(["You help.\n\nThis chat belongs to a project. The system attaches what it knows about the project to the message you answer.", true])]
    #[TestWith(["You help.\n\nThis chat belongs to a project. The person's personal memory is closed here.", true])]
    #[TestWith(['You help.', false])]
    public function testARunStoredBeforeItsProjectWasKeptIsKnownByItsPrompt(string $basePrompt, bool $inProject): void
    {
        $stored = json_decode((new ChatRunState(self::RUN_ID, 7, 11, 5, null, null, 'en', $basePrompt, [], 1))->stored(2, 1, 5, null), true, flags: \JSON_THROW_ON_ERROR);
        $says = (new ChatRunCodec())->decode(json_encode($stored, \JSON_THROW_ON_ERROR));
        unset($stored['filesFirst']);
        $older = (new ChatRunCodec())->decode(json_encode($stored, \JSON_THROW_ON_ERROR));

        self::assertInstanceOf(ChatRunState::class, $says);
        self::assertInstanceOf(ChatRunState::class, $older);
        self::assertFalse($says->filesFirst, 'a run that says it itself is not read by its prompt');
        self::assertSame($inProject, $older->filesFirst);
    }

    /** An earlier release kept a read that failed or was declined as well, and nothing stored tells it from one that worked. */
    public function testTheReadsAnEarlierReleaseStoredAreNotTakenForOnesThatWorked(): void
    {
        $state = new ChatRunState(self::RUN_ID, 7, 11, 5, null, null, 'en', 'You help.', [['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'web_fetch', 'content' => 'The person declined this step.']], 1);
        $stored = json_decode($state->stored(2, 1, 5, null), true, flags: \JSON_THROW_ON_ERROR);
        unset($stored['workedReads']);
        $stored['reads'] = ['r:abc' => 0];

        $read = (new ChatRunCodec())->decode(json_encode($stored, \JSON_THROW_ON_ERROR));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame([], $read->reads);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function forgedIncognitoRuns(): iterable
    {
        $base = ['kind' => 'chat', 'runId' => self::RUN_ID, 'userId' => 7, 'status' => 'running', 'messages' => [], 'basePrompt' => '', 'locale' => 'en'];
        yield 'incognito in a chat' => [[...$base, 'chatId' => 11, 'incognito' => str_repeat('b', 64)]];
        yield 'no chat and no session' => [[...$base, 'chatId' => 0]];
        yield 'no chat and a session that is no hash' => [[...$base, 'chatId' => 0, 'incognito' => 'secret']];
    }

    /**
     * @param array<string, mixed> $stored
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('forgedIncognitoRuns')]
    public function testARunBelongsToAChatOrToASessionNeverBothNorNone(array $stored): void
    {
        self::assertNull((new ChatRunCodec())->decode(json_encode($stored, \JSON_THROW_ON_ERROR)));
    }

    public function testAStoredChatRunShowsNoIncognitoFiles(): void
    {
        $stored = json_encode(['kind' => 'chat', 'runId' => self::RUN_ID, 'userId' => 7, 'chatId' => 11, 'status' => 'running', 'messages' => [], 'basePrompt' => '', 'locale' => 'en', 'shown' => [41]], \JSON_THROW_ON_ERROR);

        $read = (new ChatRunCodec())->decode($stored);

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame([], $read->shown);
        self::assertNull($read->lifetimeSeconds(), 'a stored chat run keeps the usual retention');
    }

    public function testForgedPicturesAreDroppedAndCapped(): void
    {
        $stored = json_encode(['kind' => 'chat', 'runId' => self::RUN_ID, 'userId' => 7, 'chatId' => 11, 'status' => 'running', 'messages' => [], 'basePrompt' => '', 'locale' => 'en',
            'analyzed' => ['4', -1, 0, 1, 1, ...range(2, 20)]], \JSON_THROW_ON_ERROR);

        $read = (new ChatRunCodec())->decode($stored);

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame(range(1, ChatRunFileTools::MAX_PICTURES), $read->analyzed);
        self::assertCount(ChatRunFileTools::MAX_PICTURES, $read->analyzed);
    }

    public function testNotesAndTheFoldedHeadSurviveACheckpoint(): void
    {
        $state = new ChatRunState(self::RUN_ID, 7, 11, 5, 'anthropic', 'claude-sonnet-5-5', 'de', 'Base prompt', [['role' => 'user', 'content' => 'Q'], ['role' => 'assistant', 'content' => 'A']], 100);
        $state->head = 1;
        $state->window = 200_000;
        $state->maxOutput = 64_000;
        $state->thinking = ['reasoning' => true, 'reasoning_effort' => 'high', 'modelFeatures' => ['reasoning']];
        $state->compactions = 2;
        $state->notes = new ChatRunNotes('Find the price.', facts: [['text' => 'The hob costs 749 euros.', 'ref' => 'message 10']], files: [['id' => 4711, 'name' => 'plan.pdf', 'what' => '']], messages: [10]);

        $read = (new ChatRunCodec())->decode($state->stored(4, 3, 200, 9_999));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame(1, $read->head);
        self::assertSame(200_000, $read->window);
        self::assertSame(64_000, $read->maxOutput);
        self::assertSame(['reasoning' => true, 'reasoning_effort' => 'high', 'modelFeatures' => ['reasoning']], $read->thinking);
        self::assertSame(2, $read->compactions);
        self::assertEquals($state->notes, $read->notes);
    }

    /**
     * @param array<string, mixed> $kept
     */
    #[TestWith([null, []], 'a run stored before the level was kept')]
    #[TestWith(['high', []], 'not a set of options')]
    #[TestWith([['reasoning' => '1', 'reasoning_effort' => 3, 'disable_thinking' => 'no', 'modelFeatures' => 'reasoning', 'provider' => 'other'], []], 'forged options')]
    #[TestWith([['reasoning' => false, 'modelFeatures' => ['tool_use', 7]], ['reasoning' => false, 'modelFeatures' => ['tool_use']]], 'thinking off')]
    public function testAStoredThinkingLevelIsReadOnlyAsWhatItIs(mixed $stored, array $kept): void
    {
        $run = ['kind' => 'chat', 'runId' => self::RUN_ID, 'userId' => 7, 'chatId' => 11, 'status' => 'running', 'messages' => [], 'basePrompt' => '', 'locale' => 'en'];

        $read = (new ChatRunCodec())->decode(json_encode(null === $stored ? $run : [...$run, 'thinking' => $stored], \JSON_THROW_ON_ERROR));

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame($kept, $read->thinking);
    }

    public function testAForgedHeadIsClampedAndForgedNotesAreChecked(): void
    {
        $stored = json_encode(['kind' => 'chat', 'runId' => self::RUN_ID, 'userId' => 7, 'chatId' => 11, 'status' => 'running', 'messages' => [['role' => 'user', 'content' => 'Q']], 'basePrompt' => '', 'locale' => 'en',
            'head' => 99, 'window' => -5, 'maxOutput' => 0, 'notes' => ['goal' => 'x', 'facts' => [['text' => 'data:image/png;base64,AAAA']]]], \JSON_THROW_ON_ERROR);

        $read = (new ChatRunCodec())->decode($stored);

        self::assertInstanceOf(ChatRunState::class, $read);
        self::assertSame(1, $read->head);
        self::assertNull($read->window);
        self::assertNull($read->maxOutput);
        self::assertNotNull($read->notes);
        self::assertStringNotContainsString('base64', $read->notes->json());
    }
}
