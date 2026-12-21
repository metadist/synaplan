<?php

declare(strict_types=1);

namespace App\Service\Auth;

/**
 * One password sign-in that {@see LoginThrottle} let through and is waiting
 * to hear the outcome of. It names the two windows the outcome counts in
 * and the place it holds in them until then.
 */
final readonly class LoginAttempt
{
    public function __construct(
        public string $connectionKey,
        public ?string $addressKey,
        public string $id,
    ) {
    }
}
