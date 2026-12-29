<?php

declare(strict_types=1);

namespace App\Service\Usage;

use App\Service\RateLimitService;

/**
 * What is known of a prompt before its call: the tokens the provider counted
 * for the call before it, whose prompt this one repeats, and what joined it
 * since. A chat run knows both, so a call the person stops need not be
 * guessed from the bytes of the whole prompt ({@see StoppedStreamUsage}).
 */
final readonly class PromptSoFar
{
    /**
     * @param int $repeated tokens the provider counted for the prompt of the call before
     * @param int $added    tokens that joined it since, estimated
     */
    public function __construct(
        public int $repeated,
        public int $added,
    ) {
    }

    /** Null when no call came before, or when the prompt is no longer the one it sent. */
    public static function since(int $repeated, int $addedChars): ?self
    {
        return $repeated > 0 && $addedChars >= 0 ? new self($repeated, RateLimitService::estimateTokens($addedChars)) : null;
    }

    public function tokens(): int
    {
        return $this->repeated + $this->added;
    }
}
