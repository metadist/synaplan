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
            $before = FileHelper::versionStamp($absolutePath);
            $result = $read();
            if (self::READS === $reads || \in_array(FileHelper::versionStamp($absolutePath), [$before, null], true)) {
                return $result;
            }
        }
    }
}
