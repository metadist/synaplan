<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Service\Http\AddressBucket;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Slows password guessing on the sign-in form.
 *
 * Two windows count wrong passwords, not sign-ins: one per connection
 * ({@see AddressBucket}, `LOGIN_IP_LIMIT`) and one per account address,
 * keyed by its hash (`LOGIN_ADDRESS_LIMIT`). The first stops one machine
 * walking a list of accounts; the second stops many machines sharing the
 * work on one account. While either is full the form answers 429 before the
 * password is looked at, for every address alike, so the answer says nothing
 * about whether an account exists.
 *
 * A correct password clears the address window. It does not clear the
 * connection window: otherwise a guesser would sign in to an account of
 * their own between tries.
 */
final readonly class LoginThrottle
{
    public function __construct(
        #[Autowire(service: 'limiter.login_ip')]
        private RateLimiterFactoryInterface $ipLimiter,
        #[Autowire(service: 'limiter.login_address')]
        private RateLimiterFactoryInterface $addressLimiter,
    ) {
    }

    /**
     * Seconds to wait when this attempt must not be tried, null when it may.
     */
    public function retryAfter(string $email, ?string $clientIp): ?int
    {
        $waits = [
            $this->wait($this->ipLimiter, AddressBucket::of($clientIp)),
            '' !== self::addressKey($email) ? $this->wait($this->addressLimiter, self::addressKey($email)) : null,
        ];
        $waits = array_filter($waits, static fn (?int $wait): bool => null !== $wait);

        return [] === $waits ? null : max($waits);
    }

    public function failed(string $email, ?string $clientIp): void
    {
        $this->ipLimiter->create(AddressBucket::of($clientIp))->consume();
        if ('' !== self::addressKey($email)) {
            $this->addressLimiter->create(self::addressKey($email))->consume();
        }
    }

    public function succeeded(string $email): void
    {
        if ('' !== self::addressKey($email)) {
            $this->addressLimiter->create(self::addressKey($email))->reset();
        }
    }

    private function wait(RateLimiterFactoryInterface $limiter, string $key): ?int
    {
        $state = $limiter->create($key)->consume(0);
        if ($state->getRemainingTokens() > 0) {
            return null;
        }

        return max(1, $state->getRetryAfter()->getTimestamp() - time());
    }

    private static function addressKey(string $email): string
    {
        $email = mb_strtolower(trim($email));

        return '' === $email ? '' : hash('sha256', $email);
    }
}
