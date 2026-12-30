<?php

declare(strict_types=1);

namespace App\Service\File\Index;

/**
 * How far indexing a file got inside the request that asked for it.
 */
final readonly class IndexOutcome
{
    private function __construct(
        public bool $success,
        public bool $pending,
        public int $chunks,
        public string $groupKey,
        public string $provider,
    ) {
    }

    /** All of the text is in the index. */
    public static function done(int $chunks, string $groupKey, string $provider): self
    {
        return new self(true, false, $chunks, $groupKey, $provider);
    }

    /** A worker indexes the rest; `$chunks` are in the index so far. */
    public static function pending(int $chunks, string $groupKey, string $provider): self
    {
        return new self(true, true, $chunks, $groupKey, $provider);
    }

    /** Nothing of the file is in the index, and the file says so. */
    public static function failed(string $groupKey): self
    {
        return new self(false, false, 0, $groupKey, '');
    }
}
