<?php

declare(strict_types=1);

namespace App\AI\Provider;

/**
 * The dev model ({@see TestProvider}) on a run of the chat loop, for
 * `mcp:<tool> {arguments}` in the person's message: it calls that one tool of
 * a connection, the way {@see TestMcpFetchPlan} plans it on the classic path.
 *
 * A run declares the person's connections behind `connected_tools`, so the
 * dev model takes the steps a real model takes: list the tools, open the one
 * whose name ends with the marker's tool, call it with the marker's
 * arguments, and answer with the call's text.
 */
final class TestMcpLoopCalls
{
    /** {@see \App\Service\Chat\Loop\ConnectedToolCatalog::NAME}. */
    private const CATALOG = 'connected_tools';

    /**
     * The next step as a provider response; null when the turn is not such a
     * run or the tool is nowhere to be found.
     *
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options
     *
     * @return array<string, mixed>|null
     */
    public static function next(array $messages, array $options): ?array
    {
        $declared = self::declared($options);
        if ([] === $declared) {
            return null;
        }
        $userAt = self::lastUserIndex($messages);
        $marker = null === $userAt ? null : TestMcpFetchPlan::parse(self::text($messages[$userAt]['content'] ?? ''));
        if (null === $marker) {
            return null;
        }

        $after = array_slice($messages, $userAt + 1);
        $last = [] !== $after ? $after[array_key_last($after)] : [];
        $lastTool = 'tool' === ($last['role'] ?? '') ? (string) ($last['name'] ?? '') : null;
        $id = 'call_test_mcp_'.count($after);

        $wire = self::matching($declared, $marker['tool']);
        if (null !== $wire) {
            return $lastTool === $wire
                ? self::reply(self::text($last['content'] ?? ''))
                : self::call($id, $wire, $marker['arguments']);
        }
        if (!in_array(self::CATALOG, $declared, true)) {
            return null;
        }
        if (null === $lastTool) {
            return [] === $after ? self::call($id, self::CATALOG, []) : null;
        }
        if (self::CATALOG !== $lastTool) {
            return null;
        }
        $listed = self::matching(self::listed(self::text($last['content'] ?? '')), $marker['tool']);

        return null === $listed ? null : self::call($id, self::CATALOG, ['use' => [$listed]]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string>
     */
    private static function declared(array $options): array
    {
        $names = [];
        foreach (is_array($options['tools'] ?? null) ? $options['tools'] : [] as $tool) {
            $name = is_array($tool) && is_array($tool['function'] ?? null) ? ($tool['function']['name'] ?? null) : null;
            if (is_string($name) && '' !== $name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The names of a `connected_tools` listing: one `- <name>: …` per line.
     *
     * @return list<string>
     */
    private static function listed(string $listing): array
    {
        preg_match_all('/^- ([A-Za-z0-9_-]+)/m', $listing, $m);

        return $m[1];
    }

    /**
     * The name that is the tool, or ends with it after a separator: a
     * connection's tools carry the connection in front.
     *
     * @param list<string> $names
     */
    private static function matching(array $names, string $tool): ?string
    {
        $suffix = (string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $tool);
        foreach ($names as $name) {
            if (self::CATALOG !== $name && 1 === preg_match('/(?:^|[_-])'.preg_quote($suffix, '/').'$/i', $name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $messages
     */
    private static function lastUserIndex(array $messages): ?int
    {
        for ($i = count($messages) - 1; $i >= 0; --$i) {
            if ('user' === ($messages[$i]['role'] ?? '')) {
                return $i;
            }
        }

        return null;
    }

    private static function text(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        $parts = [];
        foreach (is_array($content) ? $content : [] as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $parts[] = $part['text'];
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function call(string $id, string $name, array $arguments): array
    {
        return [
            'content' => '',
            'tool_calls' => [[
                'id' => $id,
                'type' => 'function',
                'function' => ['name' => $name, 'arguments' => [] === $arguments ? '{}' : json_encode($arguments, JSON_THROW_ON_ERROR)],
            ]],
            'finish_reason' => 'tool_calls',
            'usage' => self::usage(8),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function reply(string $text): array
    {
        return ['content' => $text, 'usage' => self::usage((int) ceil(strlen($text) / 4))];
    }

    /**
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens: int, cache_creation_tokens: int}
     */
    private static function usage(int $completion): array
    {
        return ['prompt_tokens' => 10, 'completion_tokens' => $completion, 'total_tokens' => 10 + $completion, 'cached_tokens' => 0, 'cache_creation_tokens' => 0];
    }
}
