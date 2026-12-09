<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\MessagesEventEmitter;
use App\AI\Messages\Tools\GatewayToolActivity;
use App\AI\Messages\Tools\GatewayToolCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a Synaplan client is told about a tool call of the gateway: four
 * names, the words of a search, the host of a page, and nothing else.
 */
final class GatewayToolActivityTest extends TestCase
{
    /**
     * @param array{kind: string, serverId: int, tool: string, annotations: array<string, mixed>}|null $entry
     */
    #[DataProvider('entries')]
    public function testOnlySynaplansOwnToolsAreNamed(?array $entry, string $expected): void
    {
        $this->assertSame($expected, GatewayToolActivity::publicName($entry));
    }

    /**
     * @return iterable<string, array{0: array{kind: string, serverId: int, tool: string, annotations: array<string, mixed>}|null, 1: string}>
     */
    public static function entries(): iterable
    {
        yield 'web search' => [self::entry(GatewayToolCatalog::KIND_NATIVE, 'web_search'), 'web_search'];
        yield 'page read' => [self::entry(GatewayToolCatalog::KIND_NATIVE, 'web_fetch'), 'web_fetch'];
        yield 'knowledge search' => [self::entry(GatewayToolCatalog::KIND_NATIVE, 'knowledge_search'), 'knowledge_search'];
        yield 'document read' => [self::entry(GatewayToolCatalog::KIND_NATIVE, 'read_document'), 'read_document'];
        yield 'another built-in' => [self::entry(GatewayToolCatalog::KIND_NATIVE, 'analyze_image'), 'tool'];
        yield 'a custom tool that is called like the search' => [self::entry(GatewayToolCatalog::KIND_CUSTOM, 'web_search'), 'tool'];
        yield 'a tool of a connected server that is called like the search' => [self::entry(GatewayToolCatalog::KIND_MCP, 'web_search', 3), 'tool'];
        yield 'a call the catalog does not know' => [null, 'tool'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('details')]
    public function testTheDetailIsTheSearchWordsOrTheHostAndNothingElse(string $tool, array $arguments, ?string $expected): void
    {
        $this->assertSame($expected, GatewayToolActivity::detail($tool, $arguments));
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string|null}>
     */
    public static function details(): iterable
    {
        yield 'the words of a web search' => ['web_search', ['query' => 'current Node LTS'], 'current Node LTS'];
        yield 'the words of a knowledge search' => ['knowledge_search', ['query' => '  notice period '], 'notice period'];
        yield 'line breaks, tabs and control characters become one space' => ['web_search', ['query' => "a\r\n\tb\x00c"], 'a b c'];
        yield 'marks that turn the reading direction are dropped' => ['web_search', ['query' => "report\u{202E}fdp.exe\u{2066}"], 'reportfdp.exe'];
        yield 'the single direction marks are dropped too' => ['web_search', ['query' => "a\u{061C}b\u{200E}c\u{200F}d"], 'abcd'];
        yield 'every embedding, override and isolate is dropped' => ['knowledge_search', ['query' => "\u{202A}a\u{202B}b\u{202C}c\u{202D}d\u{2067}e\u{2068}f\u{2069}"], 'abcdef'];
        yield 'a host keeps no direction mark either' => ['web_fetch', ['url' => "https://exa\u{200F}mple.com/path"], 'example.com'];
        yield 'no words' => ['web_search', ['query' => "  \n "], null];
        yield 'words that are no text' => ['web_search', ['query' => ['a', 'b']], null];
        yield 'broken bytes' => ['web_search', ['query' => "caf\xE9"], null];
        yield 'no query' => ['web_search', [], null];
        yield 'the host of a page' => ['web_fetch', ['url' => 'https://nodejs.org/en/about/previous-releases?page=2#lts'], 'nodejs.org'];
        yield 'sign-in part, port, path and query stay out' => ['web_fetch', ['url' => ' https://user:pw@Docs.Example.com:8443/private/report?token=abc '], 'docs.example.com'];
        yield 'an address without a host' => ['web_fetch', ['url' => 'not an address'], null];
        yield 'an address that is no text' => ['web_fetch', ['url' => 12], null];
        yield 'no address' => ['web_fetch', [], null];
        yield 'a document read says nothing' => ['read_document', ['file_id' => 12], null];
        yield 'any other call says nothing' => ['tool', ['query' => 'never shown', 'url' => 'https://example.com/'], null];
    }

    public function testALongDetailIsCutBetweenCharacters(): void
    {
        $detail = GatewayToolActivity::detail('web_search', ['query' => str_repeat('ä', GatewayToolActivity::DETAIL_MAX_CHARS + 40)]);

        $this->assertSame(str_repeat('ä', GatewayToolActivity::DETAIL_MAX_CHARS), $detail);
        $this->assertSame(160, GatewayToolActivity::DETAIL_MAX_CHARS);
    }

    public function testACallIsAnnouncedAndClosedOnTheStream(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        }, activity: true);
        $emitter->relay('message_start', ['type' => 'message_start', 'message' => ['id' => 'm1']], isFinalTurn: false);

        $activity = new GatewayToolActivity($emitter);
        $page = self::entry(GatewayToolCatalog::KIND_NATIVE, 'web_fetch');
        $foreign = self::entry(GatewayToolCatalog::KIND_MCP, 'web_search', 3);
        $activity->started($page, ['url' => 'https://nodejs.org/en/about']);
        $activity->ended($page, false);
        $activity->started($foreign, ['query' => 'never shown']);
        $activity->ended($foreign, true);
        $activity->started(null, ['query' => 'never shown']);
        $activity->ended(null, false);

        $this->assertSame([
            ['type' => 'synaplan_activity', 'tool' => 'web_fetch', 'phase' => 'start', 'detail' => 'nodejs.org'],
            ['type' => 'synaplan_activity', 'tool' => 'web_fetch', 'phase' => 'end', 'ok' => false],
            ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'start'],
            ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'end', 'ok' => true],
            ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'start'],
            ['type' => 'synaplan_activity', 'tool' => 'tool', 'phase' => 'end', 'ok' => false],
        ], array_column(\array_slice($events, 1), 'data'));
    }

    public function testNothingIsSaidToAClientThatDidNotAsk(): void
    {
        $events = [];
        $emitter = new MessagesEventEmitter(static function (array $chunk) use (&$events): void {
            $events[] = $chunk;
        });
        $emitter->relay('message_start', ['type' => 'message_start', 'message' => ['id' => 'm1']], isFinalTurn: false);

        $activity = new GatewayToolActivity($emitter);
        $search = self::entry(GatewayToolCatalog::KIND_NATIVE, 'web_search');
        $activity->started($search, ['query' => 'current Node LTS']);
        $activity->ended($search, true);

        $this->assertSame(['message_start'], array_column($events, 'event'));
    }

    /**
     * @return array{kind: string, serverId: int, tool: string, annotations: array<string, mixed>}
     */
    private static function entry(string $kind, string $tool, int $serverId = 0): array
    {
        return ['kind' => $kind, 'serverId' => $serverId, 'tool' => $tool, 'annotations' => ['readOnlyHint' => true]];
    }
}
