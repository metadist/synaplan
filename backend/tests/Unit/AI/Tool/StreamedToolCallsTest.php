<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Tool;

use App\AI\Tool\StreamedToolCalls;
use PHPUnit\Framework\TestCase;

final class StreamedToolCallsTest extends TestCase
{
    private const TOOLS = ['tools' => [['type' => 'function', 'function' => ['name' => 'read_file']]]];

    public function testAStreamThatOnlyPassesDeltasOnGetsItsCallsFolded(): void
    {
        $calls = new StreamedToolCalls(self::TOOLS);
        $seen = [];
        $onChunk = $calls->watch(static function (mixed $chunk) use (&$seen): void {
            $seen[] = $chunk;
        });

        $onChunk('Let me look.');
        $onChunk(['type' => 'tool_call_delta', 'index' => 0, 'id' => 'rp4wzRv0x', 'name' => 'read_file', 'arguments' => '{"id":']);
        $onChunk(['type' => 'tool_call_delta', 'index' => 0, 'id' => null, 'name' => null, 'arguments' => '"f7"}']);
        $onChunk(['type' => 'tool_call_delta', 'index' => 1, 'id' => 'KkAIHmIQD', 'name' => 'search_files', 'arguments' => '{"query":"oak"}']);

        self::assertCount(4, $seen, 'every chunk goes on to the caller unchanged');
        self::assertSame('Let me look.', $seen[0]);

        $result = $calls->into(['usage' => ['total_tokens' => 9]]);

        self::assertSame(['total_tokens' => 9], $result['usage']);
        self::assertSame([
            ['id' => 'rp4wzRv0x', 'type' => 'function', 'function' => ['name' => 'read_file', 'arguments' => '{"id":"f7"}']],
            ['id' => 'KkAIHmIQD', 'type' => 'function', 'function' => ['name' => 'search_files', 'arguments' => '{"query":"oak"}']],
        ], $result['tool_calls']);
    }

    public function testCallsTheProviderReturnedItselfWin(): void
    {
        $calls = new StreamedToolCalls(self::TOOLS);
        $calls->watch(static function (): void {
        })(['type' => 'tool_call_delta', 'index' => 0, 'id' => 'a', 'name' => 'read_file', 'arguments' => '{}']);
        $own = [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'read_file', 'arguments' => '{"id":"f7"}'], 'thought_signature' => 'sig']];

        self::assertSame($own, $calls->into(['tool_calls' => $own])['tool_calls']);
    }

    public function testAnAnswerWithoutCallsGetsNone(): void
    {
        $calls = new StreamedToolCalls(self::TOOLS);
        $calls->watch(static function (): void {
        })('Week 12.');

        self::assertSame(['usage' => []], $calls->into(['usage' => []]));
    }

    public function testACallThatDeclaredNoToolsIsLeftAlone(): void
    {
        $calls = new StreamedToolCalls(['model' => 'some-model']);
        $onChunk = static function (mixed $chunk): void {
        };

        self::assertSame($onChunk, $calls->watch($onChunk));
        self::assertSame(['usage' => []], $calls->into(['usage' => []]));
        self::assertNull($calls->into(null));
    }

    public function testAThoughtSignatureStaysOnItsCall(): void
    {
        $calls = new StreamedToolCalls(self::TOOLS);
        $calls->watch(static function (): void {
        })(['type' => 'tool_call_delta', 'index' => 0, 'id' => 'call_1', 'name' => 'read_file', 'arguments' => '{}', 'thought_signature' => 'sig-1']);

        self::assertSame('sig-1', $calls->into([])['tool_calls'][0]['thought_signature']);
    }
}
