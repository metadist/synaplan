<?php

declare(strict_types=1);

namespace App\AI\Provider;

/**
 * The plan of the dev planner ({@see TestProvider}) for `mcp:<tool> {arguments}`
 * in a message: one MCP call, the way `websearch:` asks for a web search. E2E
 * tests use it to make Synaplan call a connection deterministically.
 *
 * The plan runs mcp_fetch on the connection that the planner prompt lists with
 * that tool, and replies with the call's text. The arguments keep their case:
 * space names and ids are not lowercased like the rest of the message.
 */
final class TestMcpFetchPlan
{
    /** `mcp:<tool>` and optional JSON arguments on the same line. */
    private const MARKER = '/\bmcp:([a-z0-9_.-]+)(?:[ \t]+(\{[^\n]*\}))?/i';

    public static function matches(string $text): bool
    {
        return 1 === preg_match(self::MARKER, $text);
    }

    /**
     * The tool and its arguments from the marker; null without one.
     *
     * @return array{tool: string, arguments: array<string, mixed>}|null
     */
    public static function parse(string $text): ?array
    {
        if (1 !== preg_match(self::MARKER, $text, $m)) {
            return null;
        }
        $arguments = json_decode($m[2] ?? '', true);

        return ['tool' => $m[1], 'arguments' => is_array($arguments) ? $arguments : []];
    }

    /**
     * The plan as JSON, for a planner request whose message carries the
     * marker; null without it, or when no listed connection offers the tool.
     */
    public static function answer(string $userContent, string $systemContent): ?string
    {
        $data = json_decode($userContent, true);
        $text = is_array($data) ? (string) ($data['BTEXT'] ?? '') : $userContent;
        $plan = self::plan($text, $systemContent);

        return null === $plan ? null : json_encode($plan, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function plan(string $text, string $systemContent): ?array
    {
        if (1 !== preg_match(self::MARKER, $text, $m)) {
            return null;
        }
        $tool = $m[1];
        $arguments = json_decode($m[2] ?? '', true);

        $serverId = self::serverOffering($tool, $systemContent);
        if (null === $serverId) {
            return null;
        }

        return [
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch', 'inputs' => ['arguments' => is_array($arguments) ? $arguments : []], 'params' => ['server_id' => $serverId, 'tool' => $tool]],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ];
    }

    /**
     * The connection that offers the tool, from the planner prompt: a line with
     * `server_id 3 "OpenCloud"`, then one `      - <tool>(...)` line per tool.
     */
    private static function serverOffering(string $tool, string $systemContent): ?int
    {
        $current = null;
        foreach (preg_split('/\R/', $systemContent) ?: [] as $line) {
            if (1 === preg_match('/server_id (\d+) "/', $line, $server)) {
                $current = (int) $server[1];
                continue;
            }
            if (null !== $current && 1 === preg_match('/^\s+- '.preg_quote($tool, '/').'\b/', $line)) {
                return $current;
            }
        }

        return null;
    }
}
