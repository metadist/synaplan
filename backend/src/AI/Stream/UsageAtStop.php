<?php

declare(strict_types=1);

namespace App\AI\Stream;

use App\Service\Exception\StreamCancelledException;

/**
 * Hands out what a provider named of its usage before the person stopped the
 * stream.
 *
 * A Stop is thrown from the chunk callback, so the provider's stream loop
 * never returns the counts it has read by then. Claude names the whole input
 * side with the first event and Gemini its counts with every chunk; a loop
 * that reads them wraps its callback here, and the Stop carries them to the
 * usage row ({@see \App\Service\Usage\AiChatUsageMeter::recordStopped()}).
 */
final class UsageAtStop
{
    private function __construct()
    {
    }

    /**
     * @param callable(mixed): void          $callback the chunk callback of the stream
     * @param \Closure(): array<string, int> $soFar    the counts read until now
     *
     * @return \Closure(mixed): void
     */
    public static function carriedBy(callable $callback, \Closure $soFar): \Closure
    {
        return static function (mixed $chunk) use ($callback, $soFar): void {
            try {
                $callback($chunk);
            } catch (StreamCancelledException $stop) {
                $stop->carryUsage($soFar());

                throw $stop;
            }
        };
    }
}
