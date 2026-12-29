<?php

declare(strict_types=1);

namespace App\AI\Provider;

/**
 * Names the conversation a call belongs to, so a provider can serve the
 * repeated prefix of its next call from the prompt cache.
 *
 * The key stays the same for the whole chat. OpenAI and xAI route a request
 * by it (`prompt_cache_key`), so a follow-up lands on the machine that still
 * holds the prefix. Claude has no routing key; a call with a key gets cache
 * breakpoints instead ({@see Anthropic\AnthropicPromptCache}). A call without
 * one, such as a one-off summary, pays no cache-write premium.
 *
 * The routing steps that run on every message (sorting, planning) get a key
 * of their own per chat. Their prefixes differ from the answer's, and OpenAI
 * asks for about 15 requests per minute per key, so they do not share the
 * chat's key.
 *
 * Callers set a readable key. {@see \App\AI\Pipeline\Hook\PromptCacheKeyHook}
 * replaces it with {@see opaque()} before any provider sees it, so no chat id
 * leaves the installation.
 */
final class PromptCacheKey
{
    /** The request option that carries the key. */
    public const OPTION = 'cache_key';

    /**
     * Option of a call whose last block holds for this call only: the next
     * call of the chat does not send it again. Claude's marker then goes on
     * the block before it, so the next call reads up to there.
     */
    public const LAST_BLOCK_ONCE = 'cache_last_block_once';

    /** The sorter's call on each message. */
    public const STEP_SORT = 'sort';

    /** The planner's call on each message, and its retry. */
    public const STEP_PLAN = 'plan';

    private const OPAQUE_PREFIX = 'pc_';

    private const OPAQUE_HEX_LENGTH = 32;

    private function __construct()
    {
    }

    public static function forChat(int $chatId): string
    {
        return 'chat-'.$chatId;
    }

    public static function forChatStep(int $chatId, string $step): string
    {
        return self::forChat($chatId).'-'.$step;
    }

    /**
     * The option for one routing step of a chat, or none for a message
     * without a stored chat (incognito, an eval run).
     *
     * @return array<string, string>
     */
    public static function optionForChatStep(?int $chatId, string $step): array
    {
        return null !== $chatId && $chatId > 0 ? [self::OPTION => self::forChatStep($chatId, $step)] : [];
    }

    /** The turns of one research run's lead: each sends the prompt and the turns before it again. */
    public static function forResearchLead(string $runId): string
    {
        return 'research-'.$runId.'-lead';
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function from(array $options): ?string
    {
        $key = $options[self::OPTION] ?? null;

        return \is_string($key) && '' !== trim($key) ? $key : null;
    }

    /**
     * The key as a provider receives it: an HMAC of the readable key under
     * the installation's secret. The same chat always gets the same value,
     * and the value cannot be turned back into the chat id.
     */
    public static function opaque(string $key, #[\SensitiveParameter] string $secret): string
    {
        return self::OPAQUE_PREFIX.substr(hash_hmac('sha256', $key, $secret), 0, self::OPAQUE_HEX_LENGTH);
    }

    public static function isOpaque(string $key): bool
    {
        $hex = substr($key, \strlen(self::OPAQUE_PREFIX));

        return str_starts_with($key, self::OPAQUE_PREFIX)
            && self::OPAQUE_HEX_LENGTH === \strlen($hex)
            && ctype_xdigit($hex);
    }
}
