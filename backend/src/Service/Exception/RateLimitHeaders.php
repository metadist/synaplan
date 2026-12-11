<?php

declare(strict_types=1);

namespace App\Service\Exception;

/**
 * The headers a 429 for a rate limit carries, named like OpenAI's: a client
 * reads Retry-After to wait instead of hammering the endpoint.
 */
final class RateLimitHeaders
{
    /**
     * @param int|null $resetAt unix time the window frees a slot; null when it never does
     *
     * @return array<string, string>
     */
    public static function for(int $limit, ?int $resetAt, ?int $now = null): array
    {
        $headers = [
            'x-ratelimit-limit-requests' => (string) max(0, $limit),
            'x-ratelimit-remaining-requests' => '0',
        ];
        if (null !== $resetAt) {
            $headers['Retry-After'] = (string) max(1, $resetAt - ($now ?? time()));
        }

        return $headers;
    }
}
