<?php

declare(strict_types=1);

namespace App\AI\Pipeline\Hook;

use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallHookInterface;
use App\AI\Pipeline\AiCallResult;
use App\AI\Pipeline\AsAiCallHook;
use App\AI\Provider\PromptCacheKey;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns the readable prompt cache key into an opaque one before the call
 * reaches a provider.
 *
 * Callers name the conversation in plain form, such as `chat-42` or
 * `chat-42-plan` ({@see PromptCacheKey}). OpenAI and xAI receive the key as
 * `prompt_cache_key`. This hook swaps it for {@see PromptCacheKey::opaque()}
 * under APP_SECRET, so the provider sees the same value on every call of one
 * chat and never the chat id itself. Claude only checks that a key is there.
 *
 * Every chat call passes through the pipeline, so one place covers every
 * provider and every caller. A key that is already opaque stays as it is.
 */
#[AsAiCallHook(priority: 100)]
final readonly class PromptCacheKeyHook implements AiCallHookInterface
{
    public function __construct(
        #[Autowire('%env(APP_SECRET)%')]
        #[\SensitiveParameter]
        private string $appSecret,
    ) {
    }

    public function before(AiCall $call): AiCall
    {
        $options = $call->options->providerOptions;
        $key = PromptCacheKey::from($options);
        if (null === $key || PromptCacheKey::isOpaque($key)) {
            return $call;
        }

        $options[PromptCacheKey::OPTION] = PromptCacheKey::opaque($key, $this->appSecret);

        return $call->withOptions($call->options->withProviderOptions($options));
    }

    public function after(AiCall $call, AiCallResult $result): void
    {
    }
}
