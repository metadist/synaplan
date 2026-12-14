<?php

declare(strict_types=1);

namespace App\AI\Messages;

/**
 * Filters the client's `anthropic-beta` header before it reaches the
 * provider. On the operator's key, betas that change the price of a request
 * are dropped: the instance pays, and its budget assumes list prices. On the
 * caller's own key (`source: user`) the caller pays and every beta passes.
 *
 * A deny-list rather than an allow-list: Claude Code adds feature betas often,
 * and dropping an unknown one can make Anthropic refuse a request that uses it.
 */
final class AnthropicBetaHeader
{
    /** Prefixes of betas billed above list price. */
    private const PRICED_PREFIXES = [
        'context-1m-',
        'extended-cache-ttl-',
    ];

    private function __construct()
    {
    }

    public static function forKey(?string $header, string $keySource): ?string
    {
        if (null === $header || '' === trim($header)) {
            return null;
        }
        if ('user' === $keySource) {
            return $header;
        }

        $kept = array_filter(
            array_map('trim', explode(',', $header)),
            static fn (string $beta): bool => '' !== $beta && !self::isPriced($beta),
        );

        return [] === $kept ? null : implode(',', $kept);
    }

    private static function isPriced(string $beta): bool
    {
        foreach (self::PRICED_PREFIXES as $prefix) {
            if (str_starts_with(strtolower($beta), $prefix)) {
                return true;
            }
        }

        return false;
    }
}
