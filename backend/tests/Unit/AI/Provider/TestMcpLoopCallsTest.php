<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Provider\TestMcpLoopCalls;
use App\AI\Provider\TestProvider;
use PHPUnit\Framework\TestCase;

final class TestMcpLoopCallsTest extends TestCase
{
    private const WIRE = 'mcp_3__list_folder';
    private const ASK = 'Which folders are in my cloud? mcp:list_folder {"space":"Abc$De","path":"/"}';

    public function testItListsTheConnectedToolsFirst(): void
    {
        $step = TestMcpLoopCalls::next([self::user(self::ASK)], self::tools('web_search', 'connected_tools'));

        self::assertSame('connected_tools', $step['tool_calls'][0]['function']['name'] ?? null);
        self::assertSame('{}', $step['tool_calls'][0]['function']['arguments']);
    }

    public function testItOpensTheListedToolThatEndsWithTheMarkersName(): void
    {
        $listing = "- mcp_3__list_folders_shared: Other\n- ".self::WIRE.": Lists a folder\n- mcp_3__read_file: Reads";
        $step = TestMcpLoopCalls::next(
            [self::user(self::ASK), self::called('connected_tools'), self::toolResult('connected_tools', $listing)],
            self::tools('connected_tools'),
        );

        self::assertSame('connected_tools', $step['tool_calls'][0]['function']['name'] ?? null);
        self::assertSame(['use' => [self::WIRE]], json_decode($step['tool_calls'][0]['function']['arguments'], true));
    }

    public function testItCallsTheOpenedToolWithTheArgumentsInTheirCase(): void
    {
        $step = TestMcpLoopCalls::next(
            [self::user(self::ASK), self::called('connected_tools'), self::toolResult('connected_tools', 'Open now: '.self::WIRE.'.')],
            self::tools('connected_tools', self::WIRE),
        );

        self::assertSame(self::WIRE, $step['tool_calls'][0]['function']['name'] ?? null);
        self::assertSame(['space' => 'Abc$De', 'path' => '/'], json_decode($step['tool_calls'][0]['function']['arguments'], true));
    }

    public function testItAnswersWithTheTextOfTheCall(): void
    {
        $step = (new TestProvider())->chat(
            [self::user(self::ASK), self::called(self::WIRE), self::toolResult(self::WIRE, 'folders: e2e-mcp-1')],
            ['model' => 'test-model'] + self::tools('connected_tools', self::WIRE),
        );

        self::assertSame('folders: e2e-mcp-1', $step['content']);
        self::assertArrayNotHasKey('tool_calls', $step);
    }

    public function testEachStepHasItsOwnCallId(): void
    {
        $first = TestMcpLoopCalls::next([self::user(self::ASK)], self::tools('connected_tools'));
        $third = TestMcpLoopCalls::next(
            [self::user(self::ASK), self::called('connected_tools'), self::toolResult('connected_tools', 'Open now.')],
            self::tools('connected_tools', self::WIRE),
        );

        self::assertNotSame($first['tool_calls'][0]['id'] ?? null, $third['tool_calls'][0]['id'] ?? null);
    }

    public function testItStaysOutOfATurnWithoutTheMarkerOrWithoutConnections(): void
    {
        self::assertNull(TestMcpLoopCalls::next([self::user('Which folders are in my cloud?')], self::tools('connected_tools')));
        self::assertNull(TestMcpLoopCalls::next([self::user(self::ASK)], self::tools('web_search')));
        self::assertNull(TestMcpLoopCalls::next([self::user(self::ASK)], []));
    }

    public function testItGivesUpWhenNoConnectionOffersTheTool(): void
    {
        $step = TestMcpLoopCalls::next(
            [self::user(self::ASK), self::called('connected_tools'), self::toolResult('connected_tools', '- mcp_3__read_file: Reads')],
            self::tools('connected_tools'),
        );

        self::assertNull($step);
    }

    public function testTheMarkerOfAnEarlierMessageDoesNotCount(): void
    {
        $step = TestMcpLoopCalls::next(
            [self::user(self::ASK), ['role' => 'assistant', 'content' => 'Done.'], self::user('Thanks!')],
            self::tools('connected_tools'),
        );

        self::assertNull($step);
    }

    public function testAMessageInPartsIsRead(): void
    {
        $step = TestMcpLoopCalls::next(
            [['role' => 'user', 'content' => [['type' => 'text', 'text' => self::ASK]]]],
            self::tools('connected_tools'),
        );

        self::assertSame('connected_tools', $step['tool_calls'][0]['function']['name'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function user(string $text): array
    {
        return ['role' => 'user', 'content' => $text];
    }

    /**
     * @return array<string, mixed>
     */
    private static function called(string $name): array
    {
        return ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'c', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{}']]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function toolResult(string $name, string $content): array
    {
        return ['role' => 'tool', 'tool_call_id' => 'c', 'name' => $name, 'content' => $content];
    }

    /**
     * @return array{tools: list<array<string, mixed>>}
     */
    private static function tools(string ...$names): array
    {
        return ['tools' => array_map(
            static fn (string $name): array => ['type' => 'function', 'function' => ['name' => $name, 'parameters' => ['type' => 'object']]],
            array_values($names),
        )];
    }
}
