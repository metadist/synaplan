<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * Reading a document takes a while, and somebody can save it in the office
 * editor meanwhile. What was read is then the text of the version before, and
 * whoever stores it puts it over the new one. So it is read again.
 */
final class SettledRead
{
    /** Somebody who saves all the time still gets an answer. */
    private const READS = 3;

    private function __construct()
    {
    }

    /**
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    public static function of(string $absolutePath, callable $read): mixed
    {
        for ($reads = 1;; ++$reads) {
            $before = self::bytes($absolutePath);
            $result = $read();
            if (self::READS === $reads || \in_array(self::bytes($absolutePath), [$before, null], true)) {
                return $result;
            }
        }
    }

    /** Which bytes are stored there. A save puts another file in the place, so the number of the file changes with it. */
    private static function bytes(string $path): ?string
    {
        // Opened, not looked up: a node of a cluster may still know the file of the save before.
        $handle = is_file($path) ? @fopen($path, 'rb') : false;
        if (false === $handle) {
            return null;
        }
        $stat = fstat($handle);
        fclose($handle);

        return false === $stat ? null : $stat['ino'].':'.$stat['mtime'].':'.$stat['size'];
    }
}
