<?php

declare(strict_types=1);

namespace App\Service\Http;

/**
 * The key a per-connection limit counts under.
 *
 * An IPv4 address is its own key. An IPv6 address counts as its /64: a single
 * subscriber or server is handed a whole /64, so a window per full address
 * would give one machine 2^64 fresh windows. An IPv4 address written as IPv6
 * (`::ffff:203.0.113.7`) counts as the IPv4 address. No address, or one that
 * does not parse, shares the bucket `unknown`.
 */
final class AddressBucket
{
    public const UNKNOWN = 'unknown';

    private const IPV6_BYTES = 16;
    private const NETWORK_BYTES = 8;
    private const MAPPED_IPV4_PREFIX = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";

    public static function of(?string $address): string
    {
        $address = trim((string) $address);
        if (false !== filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
            return $address;
        }
        if (false === filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            return self::UNKNOWN;
        }

        $packed = inet_pton($address);
        if (false === $packed || self::IPV6_BYTES !== strlen($packed)) {
            return self::UNKNOWN;
        }
        if (str_starts_with($packed, self::MAPPED_IPV4_PREFIX)) {
            $mapped = inet_ntop(substr($packed, strlen(self::MAPPED_IPV4_PREFIX)));

            return false !== $mapped ? $mapped : self::UNKNOWN;
        }

        return bin2hex(substr($packed, 0, self::NETWORK_BYTES)).'/64';
    }
}
