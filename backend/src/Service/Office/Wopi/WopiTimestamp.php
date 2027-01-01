<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

/**
 * Which version of the stored bytes the editor knows. It gets this as the time
 * of the last change, and says it back with every save.
 *
 * The digits behind the second are made from the bytes: a storage keeps whole
 * seconds only, and whoever else writes the file in the same one, such as a
 * chat edit or a restored version, would pass for no change at all.
 */
final class WopiTimestamp
{
    private const DIGITS = 6;

    /** @param string $hash of the bytes, in hexadecimal digits */
    public static function format(int $unix, string $hash): string
    {
        $fraction = hexdec(substr($hash, 0, 12)) % 10 ** self::DIGITS;

        // CODE writes seven digits behind the second itself.
        return gmdate('Y-m-d\TH:i:s', $unix).sprintf('.%0'.self::DIGITS.'d0Z', $fraction);
    }

    /** A client may leave out the zeros at the end. */
    public static function matches(string $header, string $version): bool
    {
        return '' !== trim($header) && self::withoutZeros($header) === self::withoutZeros($version);
    }

    private static function withoutZeros(string $time): string
    {
        $time = rtrim(trim($time), 'Z');

        return str_contains($time, '.') ? rtrim(rtrim($time, '0'), '.') : $time;
    }
}
