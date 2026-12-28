<?php

declare(strict_types=1);

namespace App\AI\Provider\Anthropic;

use App\AI\Provider\PromptCacheKey;

/**
 * Cache breakpoints for a Claude chat request.
 *
 * Claude caches nothing without a `cache_control` marker. The marker goes on
 * content blocks (API version 2023-06-01), with the 5-minute TTL: a hit
 * refreshes it for free, and a write costs 1.25x against 2x for an hour.
 * Up to four markers, the most a request may carry, at the points the next
 * call starts reading again:
 *
 * - the last tool. A call whose search results are the first with citations
 *   on reads only this far: Claude then changes the system prompt on its
 *   side;
 * - the system prompt, which with the tools before it stays put for the
 *   whole conversation;
 * - the end of the thread before the current turn. The current turn opens
 *   with the turn context, which the next turn does not replay, so the
 *   next turn reads up to here;
 * - the end of the request, when the call may continue as a tool loop: each
 *   step resends this prefix and appends to it. In a run step that is the
 *   last tool result, because a note the run adds after it is not kept. In
 *   the first call of a chat turn it is the block before the last when the
 *   last one holds for that call only ({@see PromptCacheKey::LAST_BLOCK_ONCE}).
 *
 * Every message becomes a list of blocks, so a turn reads the same whether
 * or not it carries a marker. A prompt below the model's minimum is simply
 * not cached; the API raises no error.
 */
final class AnthropicPromptCache
{
    private const MARK = ['type' => 'ephemeral'];

    /** Blocks a marker cannot go on. */
    private const UNMARKABLE = ['thinking', 'redacted_thinking'];

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $requestBody the request as the provider built it
     * @param array<string, mixed> $options     the call's options; only a call with a {@see PromptCacheKey} is marked
     * @param bool                 $toolLoop    the request declares tools the model may call
     *
     * @return array<string, mixed>
     */
    public static function apply(array $requestBody, array $options, bool $toolLoop): array
    {
        if (null === PromptCacheKey::from($options)) {
            return $requestBody;
        }

        $tools = $requestBody['tools'] ?? null;
        if (\is_array($tools) && [] !== $tools) {
            $requestBody['tools'][array_key_last($tools)]['cache_control'] = self::MARK;
        }

        $system = $requestBody['system'] ?? null;
        if (\is_string($system) && '' !== trim($system)) {
            $requestBody['system'] = [['type' => 'text', 'text' => $system, 'cache_control' => self::MARK]];
        }

        $messages = $requestBody['messages'] ?? null;
        if (!\is_array($messages) || [] === $messages || !array_is_list($messages)) {
            return $requestBody;
        }
        $messages = array_map(self::asBlocks(...), $messages);
        $last = \count($messages) - 1;
        if ($last > 0) {
            $messages[$last - 1]['content'] = self::mark($messages[$last - 1]['content'], false);
        }
        $toolResult = self::lastToolResult($messages[$last]['content']);
        if ($toolLoop || null !== $toolResult) {
            $messages[$last]['content'] = self::mark($messages[$last]['content'], true, true === ($options[PromptCacheKey::LAST_BLOCK_ONCE] ?? null));
        }
        $requestBody['messages'] = $messages;

        return $requestBody;
    }

    /**
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>
     */
    private static function asBlocks(array $message): array
    {
        $content = $message['content'] ?? null;
        if (\is_string($content)) {
            $message['content'] = [['type' => 'text', 'text' => $content]];
        }

        return $message;
    }

    /**
     * Marks the last block a marker may go on, or the last tool result.
     *
     * @param bool $lastOnce the last block is not sent again, so the marker goes before it
     */
    private static function mark(mixed $blocks, bool $preferToolResult, bool $lastOnce = false): mixed
    {
        if (!\is_array($blocks) || !array_is_list($blocks)) {
            return $blocks;
        }
        $index = $preferToolResult ? self::lastToolResult($blocks) : null;
        if (null === $index) {
            for ($i = \count($blocks) - ($lastOnce ? 2 : 1); $i >= 0; --$i) {
                if (\is_array($blocks[$i]) && !\in_array($blocks[$i]['type'] ?? null, self::UNMARKABLE, true)) {
                    $index = $i;
                    break;
                }
            }
        }
        if (null !== $index) {
            $blocks[$index]['cache_control'] = self::MARK;
        }

        return $blocks;
    }

    private static function lastToolResult(mixed $blocks): ?int
    {
        if (!\is_array($blocks) || !array_is_list($blocks)) {
            return null;
        }
        for ($i = \count($blocks) - 1; $i >= 0; --$i) {
            if (\is_array($blocks[$i]) && 'tool_result' === ($blocks[$i]['type'] ?? null)) {
                return $i;
            }
        }

        return null;
    }
}
