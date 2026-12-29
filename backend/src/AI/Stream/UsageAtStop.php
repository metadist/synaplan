<?php

declare(strict_types=1);

namespace App\AI\Stream;

use App\Service\Exception\StreamCancelledException;

/**
 * Hands out what a provider named of its usage before the person stopped the
 * stream.
 *
 * A Stop is thrown from the chunk callback, or from the open request while
 * the model is silent ({@see \App\Service\Http\ConnectionHeartbeat::stoppable()}),
 * so the provider's stream loop never returns the counts it has read by then.
 * Claude names the whole input side with the first event and Gemini its counts
 * with every chunk; the loop that reads them runs in here, and the Stop
 * carries them to the usage row
 * ({@see \App\Service\Usage\AiChatUsageMeter::recordStopped()}).
 */
final class UsageAtStop
{
    private function __construct()
    {
    }

    /**
     * @template T
     *
     * @param \Closure(): T                  $read  reads the stream to its end
     * @param \Closure(): array<string, int> $soFar the counts read until now
     *
     * @return T
     */
    public static function carriedOutOf(\Closure $read, \Closure $soFar): mixed
    {
        try {
            return $read();
        } catch (\Throwable $error) {
            StreamCancelledException::within($error)?->carryUsage($soFar());

            throw $error;
        }
    }
}
