<?php

declare(strict_types=1);

namespace App\Service\Chat\Incognito;

/**
 * The secret an incognito tab makes for its session and sends as
 * `X-Incognito-Session`. The server keeps only its SHA-256: a key in Redis
 * never names the secret that unlocks it.
 */
final readonly class IncognitoSecret
{
    public const HEADER = 'X-Incognito-Session';

    /** 32 random bytes, base64url without padding. */
    private const SECRET_PATTERN = '/^[A-Za-z0-9_-]{43}$/D';

    private const HASH_PATTERN = '/^[0-9a-f]{64}$/D';

    private function __construct(public string $hash)
    {
    }

    /** The session of a header value, or null when it is not a secret a tab makes. */
    public static function fromHeader(mixed $value): ?self
    {
        if (!\is_string($value) || 1 !== preg_match(self::SECRET_PATTERN, $value)) {
            return null;
        }

        return new self(hash('sha256', $value));
    }

    public static function isHash(mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match(self::HASH_PATTERN, $value);
    }
}
