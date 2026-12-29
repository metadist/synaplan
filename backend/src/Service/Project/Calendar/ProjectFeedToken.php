<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/**
 * The secret in a calendar subscription address: 256 random bits as 43
 * characters. Whoever has it reads the dates, so only its hash is looked up.
 */
final class ProjectFeedToken
{
    private const BYTES = 32;
    private const SHAPE = '/\A[A-Za-z0-9_-]{43}\z/';

    private function __construct()
    {
    }

    public static function create(): string
    {
        return self::text(random_bytes(self::BYTES));
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return self::text(hash('sha256', $token, true));
    }

    public static function isToken(#[\SensitiveParameter] string $token): bool
    {
        return 1 === preg_match(self::SHAPE, $token);
    }

    /** In constant time. */
    public static function matches(#[\SensitiveParameter] string $token, string $hash): bool
    {
        return hash_equals($hash, self::hash($token));
    }

    private static function text(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
