<?php

declare(strict_types=1);

namespace App\AI\Messages\Tools;

use App\AI\Messages\MessagesEventEmitter;

/**
 * What a streamed gateway turn tells a Synaplan client about the tool calls
 * Synaplan runs itself: one event when a call starts and one when it ended.
 *
 * A client learns little on purpose. Four of Synaplan's own tools are named,
 * and three of them say what the call is about: the words of a search, or the
 * host of a page. Every other call — a custom tool, an MCP tool, any other
 * built-in — is `tool` without a word about its arguments.
 *
 * @phpstan-import-type DispatchEntry from GatewayToolLoop
 */
final readonly class GatewayToolActivity
{
    public const PHASE_START = 'start';
    public const PHASE_END = 'end';

    /** The name of every call that is not one of {@see self::NAMED}. */
    public const OTHER = 'tool';

    /** The longest detail a client gets, in characters. */
    public const DETAIL_MAX_CHARS = 160;

    /** Synaplan's own tools a client is told by name. */
    private const NAMED = [
        WebSearchTool::NAME,
        WebFetchTool::NAME,
        KnowledgeSearchTool::NAME,
        ReadDocumentTool::NAME,
    ];

    /** The named tools whose detail is the search words. */
    private const SEARCHES = [WebSearchTool::NAME, KnowledgeSearchTool::NAME];

    /**
     * Every Unicode mark that sets or turns the reading direction: the Arabic
     * letter mark (U+061C), the left-to-right and right-to-left marks (U+200E,
     * U+200F), the embeddings and overrides (U+202A–U+202E) and the isolates
     * (U+2066–U+2069).
     */
    private const DIRECTION_MARKS = '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public function __construct(
        private MessagesEventEmitter $emitter,
    ) {
    }

    /**
     * @param DispatchEntry|null   $entry     the catalog entry of the call, null for a call the catalog does not know
     * @param array<string, mixed> $arguments
     */
    public function started(?array $entry, array $arguments): void
    {
        $tool = self::publicName($entry);
        $this->emitter->emitActivity($tool, self::PHASE_START, detail: self::detail($tool, $arguments));
    }

    /**
     * @param DispatchEntry|null $entry
     */
    public function ended(?array $entry, bool $ok): void
    {
        $this->emitter->emitActivity(self::publicName($entry), self::PHASE_END, ok: $ok);
    }

    /**
     * The name a client is told. Only a built-in counts: a custom or MCP tool
     * that happens to be called `web_search` is not Synaplan's search.
     *
     * @param DispatchEntry|null $entry
     */
    public static function publicName(?array $entry): string
    {
        if (null === $entry || GatewayToolCatalog::KIND_NATIVE !== $entry['kind']) {
            return self::OTHER;
        }

        return \in_array($entry['tool'], self::NAMED, true) ? $entry['tool'] : self::OTHER;
    }

    /**
     * What a call is about, or null when nothing is said: the search words of
     * the two searches, the host of the page `web_fetch` reads. The path, the
     * query string and any sign-in part of an address stay out.
     *
     * @param string               $tool      a name from {@see self::publicName()}
     * @param array<string, mixed> $arguments
     */
    public static function detail(string $tool, array $arguments): ?string
    {
        if (\in_array($tool, self::SEARCHES, true)) {
            return self::clip($arguments['query'] ?? null);
        }
        if (WebFetchTool::NAME === $tool) {
            $url = $arguments['url'] ?? null;
            $host = \is_string($url) ? parse_url(trim($url), \PHP_URL_HOST) : null;

            return self::clip(\is_string($host) ? strtolower($host) : null);
        }

        return null;
    }

    /**
     * One line of at most {@see self::DETAIL_MAX_CHARS} characters, cut
     * between two code points and never inside a multi-byte one.
     */
    private static function clip(mixed $raw): ?string
    {
        if (!\is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        // The text is shown in a client's interface. Marks that turn the
        // reading direction of what follows them have no place in it.
        $line = (string) preg_replace(self::DIRECTION_MARKS, '', $raw);
        // Line breaks, tabs and other control characters become one space.
        $line = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $line));
        if ('' === $line) {
            return null;
        }

        return mb_substr($line, 0, self::DETAIL_MAX_CHARS, 'UTF-8');
    }
}
