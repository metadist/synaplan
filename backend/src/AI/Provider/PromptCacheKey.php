<?php

declare(strict_types=1);

namespace App\AI\Provider;

/**
 * Names the conversation a chat call belongs to, so a provider can serve
 * the repeated prefix of its next call from the prompt cache.
 *
 * The key stays the same for the whole chat. OpenAI and xAI route a request
 * by it (`prompt_cache_key`), so a follow-up lands on the machine that still
 * holds the prefix. Claude has no routing key; a call with a key gets cache
 * breakpoints instead ({@see Anthropic\AnthropicPromptCache}). A call without
 * one, such as a one-off summary, pays no cache-write premium.
 */
final class PromptCacheKey
{
    /** The request option that carries the key. */
    public const OPTION = 'cache_key';

    private function __construct()
    {
    }

    public static function forChat(int $chatId): string
    {
        return 'chat-'.$chatId;
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function from(array $options): ?string
    {
        $key = $options[self::OPTION] ?? null;

        return \is_string($key) && '' !== trim($key) ? $key : null;
    }
}
