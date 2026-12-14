<?php

declare(strict_types=1);

namespace App\Service\Exception;

final class RateLimitExceededException extends \RuntimeException
{
    /**
     * @param int|null $resetAt unix time the window frees a slot; null for lifetime limits
     */
    public function __construct(
        string $action,
        int $used,
        public readonly int $limit,
        ?\Throwable $previous = null,
        public readonly ?int $resetAt = null,
    ) {
        parent::__construct(
            sprintf('Rate limit exceeded for %s. Used: %d/%d', $action, $used, $limit),
            429,
            $previous,
        );
    }

    /**
     * Headers for the 429 answer: when to retry, and the limit that was hit.
     *
     * @return array<string, string>
     */
    public function headers(?int $now = null): array
    {
        return RateLimitHeaders::for($this->limit, $this->resetAt, $now);
    }
}
