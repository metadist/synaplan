<?php

declare(strict_types=1);

namespace App\AI\Provider;

/**
 * Test-provider actions for memory extraction: a deterministic contract for
 * E2E tests.
 *
 * The current user message may contain an explicit instruction of the form
 * `memorize: some_key = some value` — exactly that becomes a `create` action
 * (category `preferences`). `forget: some_key` becomes a `delete` action for
 * the existing memory with that key, read from the prompt's
 * `ID:<id> [<category>] <key>: <value>` list. Everything else returns no
 * actions so ordinary E2E chat turns never pollute or shrink the user's
 * memory list.
 */
final class TestMemoryExtraction
{
    /**
     * @return list<array{action: string, memory_id: ?int, category: ?string, key: ?string, value: ?string}>
     */
    public static function actions(string $userContent): array
    {
        $currentMessage = '';
        if (preg_match('/Current Message \(from the user\):\n(.*?)(?:\n\n|$)/s', $userContent, $m)) {
            $currentMessage = $m[1];
        }

        $actions = [];
        if (preg_match('/memorize:\s*([a-z0-9_]+)\s*=\s*([^\n]+)/i', $currentMessage, $m)) {
            $actions[] = [
                'action' => 'create',
                'memory_id' => null,
                'category' => 'preferences',
                'key' => strtolower($m[1]),
                'value' => trim($m[2]),
            ];
        }

        if (preg_match('/forget:\s*([a-z0-9_]+)/i', $currentMessage, $m)
            && preg_match('/^ID:(\d+) \[[^\]]*\] '.preg_quote(strtolower($m[1]), '/').':/m', $userContent, $existing)) {
            $actions[] = [
                'action' => 'delete',
                'memory_id' => (int) $existing[1],
                'category' => null,
                'key' => null,
                'value' => null,
            ];
        }

        return $actions;
    }
}
