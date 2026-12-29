<?php

declare(strict_types=1);

namespace App\Service\Usage;

use App\AI\Pipeline\AiCall;
use App\AI\Provider\Google\GoogleUsage;
use App\AI\Provider\PromptCacheKey;
use App\Model\ModelCatalog;
use App\Model\SpeechTokenUsage;
use App\Service\RateLimitService;

/**
 * Token counts for the row of a stream the person stopped.
 *
 * {@see named()}: Claude names the whole input side with the first event of
 * the stream, Gemini its running counts with every chunk. What they named
 * until the Stop is what the row holds.
 *
 * {@see of()}: a stream that was stopped before the provider named anything
 * is an estimate from the bytes of the prompt and of the text that streamed
 * ({@see RateLimitService::recordUsage()}). That estimate knows no cache: a
 * prompt the provider charged as a cache write went onto the row at the plain
 * input rate. Two providers have a rule the written tokens follow from:
 *
 * - Gemini 4 writes every prompt from its minimum size on
 *   ({@see GoogleUsage::writtenTokens()}).
 * - Claude writes up to the last breakpoint the request carried
 *   ({@see \App\AI\Provider\Anthropic\AnthropicPromptCache}): the whole
 *   request when it may continue as a tool loop (an order to search at its
 *   end is counted too, though it stands behind the breakpoint), otherwise the
 *   thread before the current message. A call without a cache key carries no
 *   breakpoint.
 *
 * That estimate counts nothing as read from the cache, because what the
 * provider found there is not known. So it is the most the stream can have
 * cost, never less. The prompt and completion tokens are the byte estimate's
 * own; a call no rule applies to gets no usage from here and is estimated
 * there as before.
 *
 * A step of a chat run knows more ({@see PromptSoFar}): its prompt is the one
 * the provider counted a moment ago plus what joined it since. OpenAI and
 * Claude read that repeated part from their cache, so the row holds it as
 * read. Without this a stopped step cost the person more than the finished
 * one. What OpenAI writes to its cache is not in the row.
 */
final class StoppedStreamUsage
{
    private const GOOGLE = 'google';

    private const ANTHROPIC = 'anthropic';

    private const OPENAI = 'openai';

    /** OpenAI caches no shorter prompt. Claude's minimum depends on the model and is not applied. */
    private const OPENAI_MINIMUM = 1_024;

    private function __construct()
    {
    }

    /**
     * The counts the provider named until the Stop. Output it had not named
     * yet is estimated from the text that streamed: Claude names it with its
     * last events. Gemini's running count wins over that text, because it
     * holds the thinking the stream does not show.
     *
     * @param array<string, mixed> $named    usage the Stop carried
     * @param string               $streamed text the model wrote, reasoning and tool calls included
     *
     * @return array<string, mixed> empty when the provider had named no prompt
     */
    public static function named(array $named, string $streamed): array
    {
        $promptTokens = (int) ($named['prompt_tokens'] ?? 0);
        if ($promptTokens <= 0) {
            return [];
        }

        $completionTokens = (int) ($named['completion_tokens'] ?? 0);
        if ($completionTokens <= 0) {
            $completionTokens = RateLimitService::estimateTokens(\strlen($streamed));
        }

        return [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            SpeechTokenUsage::ESTIMATED_KEY => true,
        ] + $named;
    }

    /**
     * @param string $sent      text of the whole prompt, tool definitions included
     * @param string $beforeNow text of the prompt without its last message
     * @param string $streamed  text the model wrote, reasoning and tool calls included
     *
     * @return array<string, int|bool> empty when nothing is known and no written tokens follow from a rule
     */
    public static function of(AiCall $call, string $sent, string $beforeNow, string $streamed, ?PromptSoFar $soFar = null): array
    {
        if (null !== $soFar) {
            return self::known($call, $soFar, $streamed);
        }

        $inputBytes = \strlen($sent);
        $outputBytes = \strlen($streamed);
        $totalTokens = RateLimitService::estimateTokens($inputBytes + $outputBytes);
        if (0 === $totalTokens || 0 === $inputBytes) {
            return [];
        }

        // The split RateLimitService::recordUsage() makes of a row without usage.
        $promptTokens = $totalTokens;
        if ($outputBytes > 0) {
            $ratio = $inputBytes / ($inputBytes + $outputBytes);
            $promptTokens = (int) ceil($totalTokens * $ratio);
        }

        $written = min($promptTokens, self::written($call, $promptTokens, \strlen($beforeNow) / $inputBytes));
        if ($written <= 0) {
            return [];
        }

        return [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $totalTokens - $promptTokens,
            'total_tokens' => $totalTokens,
            'cache_creation_tokens' => $written,
            SpeechTokenUsage::ESTIMATED_KEY => true,
        ];
    }

    /**
     * @return array<string, int|bool>
     */
    private static function known(AiCall $call, PromptSoFar $soFar, string $streamed): array
    {
        $promptTokens = $soFar->tokens();
        $completionTokens = RateLimitService::estimateTokens(\strlen($streamed));
        $cachedTokens = self::readsRepeated($call, $soFar) ? $soFar->repeated : 0;

        return [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            'cached_tokens' => $cachedTokens,
            'cache_creation_tokens' => min($promptTokens - $cachedTokens, self::written($call, $promptTokens, 1.0)),
            SpeechTokenUsage::ESTIMATED_KEY => true,
        ];
    }

    private static function readsRepeated(AiCall $call, PromptSoFar $soFar): bool
    {
        return match (ModelCatalog::normalizeProvider($call->provider)) {
            // It caches on its own; the key only routes the request.
            self::OPENAI => $soFar->repeated >= self::OPENAI_MINIMUM,
            self::ANTHROPIC => null !== PromptCacheKey::from($call->options->providerOptions),
            default => false,
        };
    }

    /**
     * @param float $shareBeforeNow part of the prompt that came before its last message
     */
    private static function written(AiCall $call, int $promptTokens, float $shareBeforeNow): int
    {
        $provider = ModelCatalog::normalizeProvider($call->provider);
        if (self::GOOGLE === $provider) {
            return GoogleUsage::writtenTokens((string) $call->model, $promptTokens, 0);
        }
        if (self::ANTHROPIC !== $provider || null === PromptCacheKey::from($call->options->providerOptions)) {
            return 0;
        }

        return self::mayContinueAsToolLoop($call) ? $promptTokens : (int) floor($promptTokens * min(1.0, $shareBeforeNow));
    }

    /**
     * The request ends in a breakpoint when it declares tools the model may
     * call, or when its last message is the result of one. Tools next to a
     * requested schema count too: a model that refuses a forced tool keeps
     * them, and where the schema does replace them the row is a little
     * high, never low.
     */
    private static function mayContinueAsToolLoop(AiCall $call): bool
    {
        if ([] !== $call->options->tools) {
            return true;
        }

        $messages = $call->payload->messages;
        $last = [] === $messages ? null : $messages[array_key_last($messages)];
        if (!\is_array($last)) {
            return false;
        }
        if ('tool' === ($last['role'] ?? null)) {
            return true;
        }
        foreach (\is_array($last['content'] ?? null) ? $last['content'] : [] as $block) {
            if (\is_array($block) && 'tool_result' === ($block['type'] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
