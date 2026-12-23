<?php

declare(strict_types=1);

namespace App\Service\Http;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * One window of config/packages/rate_limiter.yaml whose size is a setting.
 *
 * A size of 0 or less switches the window off: nothing is counted and
 * nothing is refused. The framework's own limiter refuses to exist with a
 * size below 1, so an operator who writes 0 would otherwise get an error
 * page instead of "no limit".
 *
 * Each window is a service of its own in config/services.yaml
 * (`app.limit_window.*`); the class alone is none.
 */
#[Exclude]
final readonly class LimitWindow
{
    public function __construct(
        private RateLimiterFactoryInterface $limiter,
        private int $limit,
    ) {
    }

    /**
     * Counts one for `$key`.
     *
     * @return int|null seconds until the next one fits; null when this one fit
     *
     * @phpstan-impure
     */
    public function take(string $key): ?int
    {
        if ($this->limit < 1) {
            return null;
        }
        $window = $this->limiter->create($key)->consume();

        return $window->isAccepted() ? null : max(1, $window->getRetryAfter()->getTimestamp() - time());
    }

    /** Is the window for `$key` full? Counts nothing. */
    public function isFull(string $key): bool
    {
        if ($this->limit < 1) {
            return false;
        }

        return $this->limiter->create($key)->consume(0)->getRemainingTokens() < 1;
    }
}
