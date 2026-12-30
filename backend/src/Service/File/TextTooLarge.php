<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * The text of a file does not fit into the memory this process has left.
 * Said before it is loaded: running out of memory ends the process without
 * an answer, and with it whatever else a worker was doing.
 */
final class TextTooLarge extends \RuntimeException
{
    /** Measured: reading, cleaning, cutting and storing a text hold it three times at once. */
    private const COPIES = 4;

    /**
     * @throws self
     */
    public static function check(int $bytes): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $bytes * self::COPIES > $limit - memory_get_usage()) {
            throw new self(\sprintf('A text of %d bytes does not fit into the memory left', $bytes));
        }
    }

    /**
     * @throws self
     */
    public static function read(string $path): string
    {
        self::check((int) @filesize($path));

        return @file_get_contents($path) ?: '';
    }
}
