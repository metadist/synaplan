<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\RunStep;
use App\Repository\RunStepRepository;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunRejectNote;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunStepLog;
use Psr\Log\NullLogger;

/**
 * A chat run writes what its step list shows into its event log, and the
 * events the list keeps into the step table, each once.
 */
final class ChatRunStepsKeptTest extends ChatLoopCase
{
    public function testAToolStepAThoughtAndASentenceBetweenStepsAreInTheLog(): void
    {
        $this->tools->results['web_search'] = 'Three results about the release.';
        $this->model(new ScriptedChatRunModel(
            new ChatRunReply('I look the release up.', [['id' => 'call_1', 'name' => 'web_search', 'args' => ['query' => 'release']]], 1_000, 'The person asks about a release.', 4200),
            new ChatRunReply('The release changed the importer.', [], 1_000, '', 900),
        ));
        $state = $this->open();
        $this->drain();

        $events = $this->events->replay($state->runId, 0);
        $byName = [];
        foreach ($events as $event) {
            $byName[$event['event']][] = $event['data'];
        }

        self::assertSame(['step' => 1, 'ms' => 4200, 'text' => 'The person asks about a release.', 'truncated' => false], $byName[ChatRunEvents::THOUGHT][0]);
        self::assertSame(['step' => 2, 'ms' => 900, 'text' => '', 'truncated' => false], $byName[ChatRunEvents::THOUGHT][1]);
        self::assertSame([['step' => 1, 'text' => 'I look the release up.', 'truncated' => false]], $byName[ChatRunEvents::SAID], 'The answer itself is not a sentence between steps.');

        $tool = $byName[ChatRunEvents::TOOL_RESULT][0];
        self::assertSame('web_search', $tool['tool']);
        self::assertSame('call_1', $tool['id']);
        self::assertSame('Three results about the release.', $tool['result']);
        self::assertSame(['query' => 'release'], json_decode($tool['args'], true));
        self::assertGreaterThanOrEqual(0, $tool['ms']);
    }

    public function testOnlyTheEventsTheListShowsAreKeptEachUnderItsSeq(): void
    {
        $rows = [];
        $steps = $this->createMock(RunStepRepository::class);
        $steps->method('record')->willReturnCallback(static function (string $runId, int $seq, string $event, string $json, int $at) use (&$rows): void {
            $rows[] = ['run' => $runId, 'seq' => $seq, 'event' => $event, 'data' => json_decode($json, true), 'at' => $at];
        });
        $this->events = new ChatRunEvents($this->keys, new ChatRunStepLog($steps, $this->clock, new NullLogger()));
        $this->tools->results['web_search'] = 'Found.';
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'x']),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open();
        $this->drain();

        self::assertSame([ChatRunEvents::TOOL_RESULT, ChatRunEvents::ENDED], array_column($rows, 'event'), 'Text deltas, step marks and call announcements are not kept.');
        $log = $this->events->replay($state->runId, 0);
        foreach ($rows as $row) {
            self::assertSame($state->runId, $row['run']);
            $same = array_values(array_filter($log, static fn (array $event): bool => $event['seq'] === $row['seq']));
            self::assertSame($row['event'], $same[0]['event'] ?? null, 'A kept step has the seq of its event.');
            self::assertSame((int) $this->clock->now()->format('Uv'), $row['at']);
        }
        self::assertSame('Found.', $rows[0]['data']['result']);
    }

    public function testADeclinedStepOfAnOlderRunIsReadWithoutWhatTheModelWasTold(): void
    {
        $row = static fn (int $seq, string $event, array $data): RunStep => new RunStep('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', $seq, $event, $data, 5);
        $steps = $this->createStub(RunStepRepository::class);
        $steps->method('ofRun')->willReturn([
            $row(1, ChatRunEvents::SAID, ['text' => 'I send the mail.']),
            $row(2, ChatRunEvents::TOOL_RESULT, ['tool' => 'send_mail', 'declined' => true, 'result' => ChatRunRejectNote::told('Later.')]),
        ]);

        $kept = (new ChatRunStepLog($steps, $this->clock, new NullLogger()))->ofRun('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P');

        self::assertSame(['text' => 'I send the mail.'], $kept[0]['data']);
        self::assertSame(['', 'Later.'], [$kept[1]['data']['result'], $kept[1]['data']['note'] ?? null]);
    }

    public function testAStepThatCannotBeKeptDoesNotStopTheRun(): void
    {
        $steps = $this->createMock(RunStepRepository::class);
        $steps->method('record')->willThrowException(new \RuntimeException('The database is away.'));
        $this->events = new ChatRunEvents($this->keys, new ChatRunStepLog($steps, $this->clock, new NullLogger()));
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search'),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open();
        $this->drain();

        self::assertSame('Done.', $this->stored($state->runId)->answer);
    }
}
