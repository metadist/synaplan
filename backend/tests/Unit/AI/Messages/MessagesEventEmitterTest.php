<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\MessagesEventEmitter;
use PHPUnit\Framework\TestCase;

final class MessagesEventEmitterTest extends TestCase
{
    public function testRemapsIndicesAndSuppressesIntermediateStops(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        });

        $emitter->relay('message_start', [
            'type' => 'message_start',
            'message' => ['id' => 'm1', 'role' => 'assistant'],
        ], isFinalTurn: false);

        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'tool_use', 'id' => 't1', 'name' => 'mcp__1__rag_search', 'input' => []],
        ], isFinalTurn: false, suppressToolNames: ['mcp__1__rag_search']);

        $emitter->relay('message_delta', [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'tool_use'],
        ], isFinalTurn: false);

        $emitter->relay('message_stop', ['type' => 'message_stop'], isFinalTurn: false);

        $emitter->resetTurnMapping();

        $emitter->relay('message_start', [
            'type' => 'message_start',
            'message' => ['id' => 'm2'],
        ], isFinalTurn: true);

        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'text', 'text' => ''],
        ], isFinalTurn: true);

        $emitter->relay('content_block_delta', [
            'type' => 'content_block_delta',
            'index' => 0,
            'delta' => ['type' => 'text_delta', 'text' => 'hi'],
        ], isFinalTurn: true);

        $emitter->relay('message_delta', [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'end_turn'],
            'usage' => ['output_tokens' => 3],
        ], isFinalTurn: true);

        $emitter->relay('message_stop', ['type' => 'message_stop'], isFinalTurn: true);

        $types = array_map(static fn (array $e): string => (string) ($e['data']['type'] ?? ''), $events);

        $this->assertSame(
            ['message_start', 'content_block_start', 'content_block_delta', 'message_delta', 'message_stop'],
            $types,
        );
        $this->assertSame(0, $events[1]['data']['index']);
        $this->assertSame(0, $events[2]['data']['index']);
        $this->assertSame(
            ['stop_reason' => 'end_turn', 'synaplan_server_tools' => ['mcp__1__rag_search']],
            $events[3]['data']['delta'],
        );
    }

    public function testEmitAssistantTextWhenTheUpstreamSentNothing(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        });

        $this->assertFalse($emitter->hasEmittedText());
        $emitter->emitAssistantText('I looked this up but could not turn the results into an answer.');
        $this->assertTrue($emitter->hasEmittedText());

        $types = array_map(static fn (array $e): string => (string) ($e['data']['type'] ?? ''), $events);
        $this->assertSame(
            ['message_start', 'content_block_start', 'content_block_delta', 'content_block_stop'],
            $types,
        );
        $this->assertSame(
            'I looked this up but could not turn the results into an answer.',
            $events[2]['data']['delta']['text'],
        );
    }

    public function testClientToolIsFlushedBeforeAFinalStopAndDroppedOnAMixedTurn(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        });

        $emitter->relay('message_start', [
            'type' => 'message_start',
            'message' => ['id' => 'm1', 'role' => 'assistant'],
        ], isFinalTurn: false);
        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'text', 'text' => ''],
        ], isFinalTurn: false);
        $emitter->relay('content_block_delta', [
            'type' => 'content_block_delta',
            'index' => 0,
            'delta' => ['type' => 'text_delta', 'text' => 'Reading the page.'],
        ], isFinalTurn: false);
        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 1,
            'content_block' => ['type' => 'tool_use', 'id' => 'toolu_fetch', 'name' => 'web_fetch', 'input' => []],
        ], isFinalTurn: false, suppressToolNames: ['web_fetch']);
        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 2,
            'content_block' => ['type' => 'tool_use', 'id' => 'toolu_write', 'name' => 'write_file', 'input' => []],
        ], isFinalTurn: false, suppressToolNames: ['web_fetch']);
        $emitter->relay('content_block_delta', [
            'type' => 'content_block_delta',
            'index' => 2,
            'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"path":"notes.md"}'],
        ], isFinalTurn: false, suppressToolNames: ['web_fetch']);
        $emitter->relay('content_block_stop', [
            'type' => 'content_block_stop',
            'index' => 2,
        ], isFinalTurn: false, suppressToolNames: ['web_fetch']);

        $beforeStop = array_map(static fn (array $e): string => (string) ($e['data']['type'] ?? ''), $events);
        $this->assertSame(['message_start', 'content_block_start', 'content_block_delta'], $beforeStop);

        $emitter->relay('message_delta', [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'tool_use'],
        ], isFinalTurn: false, suppressToolNames: ['web_fetch']);

        $afterMixed = array_map(static fn (array $e): string => (string) ($e['data']['content_block']['name'] ?? ''), $events);
        $this->assertNotContains('write_file', $afterMixed);
        $this->assertNotContains('web_fetch', $afterMixed);

        $emitter->resetTurnMapping();
        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'tool_use', 'id' => 'toolu_write', 'name' => 'write_file', 'input' => []],
        ], isFinalTurn: false, suppressToolNames: ['web_fetch']);
        $emitter->relay('content_block_delta', [
            'type' => 'content_block_delta',
            'index' => 0,
            'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"path":"notes.md","content":"Node.js 24"}'],
        ], isFinalTurn: false, suppressToolNames: ['web_fetch']);
        $emitter->relay('content_block_stop', [
            'type' => 'content_block_stop',
            'index' => 0,
        ], isFinalTurn: false, suppressToolNames: ['web_fetch']);
        $emitter->relay('message_delta', [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'tool_use'],
        ], isFinalTurn: true, suppressToolNames: ['web_fetch']);
        $emitter->relay('message_stop', ['type' => 'message_stop'], isFinalTurn: true);

        $names = [];
        foreach ($events as $event) {
            $name = $event['data']['content_block']['name'] ?? null;
            if (\is_string($name)) {
                $names[] = $name;
            }
        }
        $this->assertSame(['write_file'], $names);
        $types = array_map(static fn (array $e): string => (string) ($e['data']['type'] ?? ''), $events);
        $this->assertSame('message_delta', $types[array_key_last($types) - 1]);
        $this->assertSame('message_stop', $types[array_key_last($types)]);
        $writeIndex = null;
        foreach ($events as $event) {
            if ('write_file' === ($event['data']['content_block']['name'] ?? null)) {
                $writeIndex = $event['data']['index'];
            }
        }
        $this->assertSame(1, $writeIndex);
    }

    public function testEnsureClosedNamesHiddenToolsWhenTheFinalDeltaNeverArrived(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        });

        $emitter->relay('message_start', [
            'type' => 'message_start',
            'message' => ['id' => 'm1', 'role' => 'assistant'],
        ], isFinalTurn: false);
        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'tool_use', 'id' => 't1', 'name' => 'web_search', 'input' => []],
        ], isFinalTurn: false, suppressToolNames: ['web_search', 'web_fetch']);
        $emitter->relay('message_delta', [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'tool_use'],
        ], isFinalTurn: false);
        $emitter->relay('message_stop', ['type' => 'message_stop'], isFinalTurn: false);

        $emitter->resetTurnMapping();
        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'tool_use', 'id' => 't2', 'name' => 'web_fetch', 'input' => []],
        ], isFinalTurn: false, suppressToolNames: ['web_search', 'web_fetch']);
        $emitter->relay('message_delta', [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'tool_use'],
        ], isFinalTurn: false);

        $emitter->ensureClosed();
        $emitter->ensureClosed();

        $types = array_map(static fn (array $e): string => (string) ($e['data']['type'] ?? ''), $events);
        $this->assertSame(['message_start', 'message_delta', 'message_stop'], $types);
        $this->assertSame(['web_search', 'web_fetch'], $events[1]['data']['delta']['synaplan_server_tools']);
    }

    public function testEnsureClosedDoesNotRepeatToolsAlreadySentOnTheFinalDelta(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        });

        $emitter->relay('message_start', [
            'type' => 'message_start',
            'message' => ['id' => 'm1', 'role' => 'assistant'],
        ], isFinalTurn: false);
        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'tool_use', 'id' => 't1', 'name' => 'web_search', 'input' => []],
        ], isFinalTurn: false, suppressToolNames: ['web_search']);
        $emitter->relay('message_delta', [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'end_turn'],
        ], isFinalTurn: true);

        $emitter->ensureClosed();

        $deltas = array_values(array_filter(
            $events,
            static fn (array $event): bool => 'message_delta' === ($event['data']['type'] ?? ''),
        ));
        $this->assertCount(1, $deltas);
        $this->assertSame(
            ['stop_reason' => 'end_turn', 'synaplan_server_tools' => ['web_search']],
            $deltas[0]['data']['delta'],
        );
        $types = array_map(static fn (array $e): string => (string) ($e['data']['type'] ?? ''), $events);
        $this->assertSame('message_stop', $types[array_key_last($types)]);
    }

    public function testEnsureClosedWithoutHiddenToolsEmitsOnlyMessageStop(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        });

        $emitter->relay('message_start', [
            'type' => 'message_start',
            'message' => ['id' => 'm1', 'role' => 'assistant'],
        ], isFinalTurn: false);
        $emitter->relay('content_block_start', [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'text', 'text' => ''],
        ], isFinalTurn: false);

        $emitter->ensureClosed();

        $types = array_map(static fn (array $e): string => (string) ($e['data']['type'] ?? ''), $events);
        $this->assertSame(['message_start', 'content_block_start', 'message_stop'], $types);
    }

    public function testActivityIsNotWrittenForAClientThatDidNotAsk(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        });

        $emitter->relay('message_start', ['type' => 'message_start', 'message' => ['id' => 'm1']], isFinalTurn: false);
        $emitter->emitActivity('web_search', 'start', detail: 'current Node LTS');
        $emitter->emitActivity('web_search', 'end', ok: true);

        $this->assertSame(['message_start'], array_column($events, 'event'));
    }

    public function testActivityEventsSayWhatStartedAndHowItEnded(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        }, activity: true);

        $emitter->relay('message_start', ['type' => 'message_start', 'message' => ['id' => 'm1']], isFinalTurn: false);
        $emitter->emitActivity('web_search', 'start', detail: 'current Node LTS');
        $emitter->emitActivity('web_search', 'end', ok: false);
        $emitter->emitActivity('tool', 'start');
        $emitter->emitActivity('tool', 'start', detail: '');
        $emitter->emitActivity('tool', 'end', ok: true);

        $this->assertSame([
            ['event' => 'synaplan_activity', 'data' => ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'start', 'detail' => 'current Node LTS']],
            ['event' => 'synaplan_activity', 'data' => ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'end', 'ok' => false]],
            ['event' => 'synaplan_activity', 'data' => ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'start']],
            ['event' => 'synaplan_activity', 'data' => ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'start']],
            ['event' => 'synaplan_activity', 'data' => ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'end', 'ok' => true]],
        ], \array_slice($events, 1));
    }

    public function testActivityIsNotWrittenBeforeTheMessageOpensOrAfterItClosed(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        }, activity: true);

        $emitter->emitActivity('web_search', 'start', detail: 'too early');
        $this->assertSame([], $events);

        $emitter->relay('message_start', ['type' => 'message_start', 'message' => ['id' => 'm1']], isFinalTurn: true);
        $emitter->relay('message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']], isFinalTurn: true);
        $emitter->relay('message_stop', ['type' => 'message_stop'], isFinalTurn: true);
        $emitter->emitActivity('web_search', 'end', ok: true);

        $this->assertSame(['message_start', 'message_delta', 'message_stop'], array_column($events, 'event'));
    }

    public function testActivityLeavesTheBlocksAndTheirNumbersAlone(): void
    {
        $plain = $this->twoTurnsWithAToolRound(activity: false);
        $told = $this->twoTurnsWithAToolRound(activity: true);

        $this->assertNotContains('synaplan_activity', array_column($plain, 'event'));
        $this->assertSame(2, \count(array_filter($told, static fn (array $e): bool => 'synaplan_activity' === $e['event'])));
        $this->assertSame(
            $plain,
            array_values(array_filter($told, static fn (array $e): bool => 'synaplan_activity' !== $e['event'])),
        );
        foreach ($told as $event) {
            if ('synaplan_activity' === $event['event']) {
                $this->assertArrayNotHasKey('index', $event['data']);
            }
        }
    }

    /**
     * A first turn with a line of text and a hidden tool call, the call, then
     * the answer. The activity calls are made either way.
     *
     * @return list<array{event: string, data: array<string, mixed>}>
     */
    private function twoTurnsWithAToolRound(bool $activity): array
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        }, $activity);
        $hidden = ['web_search'];

        $emitter->relay('message_start', ['type' => 'message_start', 'message' => ['id' => 'm1']], isFinalTurn: false, suppressToolNames: $hidden);
        $emitter->relay('content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']], isFinalTurn: false, suppressToolNames: $hidden);
        $emitter->relay('content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Let me look.']], isFinalTurn: false, suppressToolNames: $hidden);
        $emitter->relay('content_block_stop', ['type' => 'content_block_stop', 'index' => 0], isFinalTurn: false, suppressToolNames: $hidden);
        $emitter->relay('content_block_start', ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 't1', 'name' => 'web_search', 'input' => []]], isFinalTurn: false, suppressToolNames: $hidden);
        $emitter->relay('content_block_stop', ['type' => 'content_block_stop', 'index' => 1], isFinalTurn: false, suppressToolNames: $hidden);
        $emitter->relay('message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use']], isFinalTurn: false, suppressToolNames: $hidden);
        $emitter->relay('message_stop', ['type' => 'message_stop'], isFinalTurn: false, suppressToolNames: $hidden);

        $emitter->emitActivity('web_search', 'start', detail: 'current Node LTS');
        $emitter->emitPing();
        $emitter->emitActivity('web_search', 'end', ok: true);

        $emitter->resetTurnMapping();
        $emitter->relay('message_start', ['type' => 'message_start', 'message' => ['id' => 'm2']], isFinalTurn: true);
        $emitter->relay('content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']], isFinalTurn: true);
        $emitter->relay('content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Node.js 24.']], isFinalTurn: true);
        $emitter->relay('content_block_stop', ['type' => 'content_block_stop', 'index' => 0], isFinalTurn: true);
        $emitter->relay('message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']], isFinalTurn: true);
        $emitter->relay('message_stop', ['type' => 'message_stop'], isFinalTurn: true);

        return $events;
    }

    public function testEmitPing(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        });
        $emitter->emitPing();
        $this->assertSame('ping', $events[0]['event']);
        $this->assertSame('ping', $events[0]['data']['type']);
    }
}
