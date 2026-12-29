<?php

declare(strict_types=1);

namespace App\Service\Chat\Run;

/**
 * Nobody reads this stream: a worker runs the turn. Its person reads the
 * answer from the record of the run, or from the chat.
 */
final class SilentFrameSink implements StreamFrameSink
{
    public function write(string $bytes): void
    {
    }
}
