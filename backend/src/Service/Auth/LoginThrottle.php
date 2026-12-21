<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Repository\UserRepository;
use App\Service\Http\AddressBucket;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Slows password guessing on the sign-in form.
 *
 * Two windows count wrong passwords, not sign-ins: one per connection
 * ({@see AddressBucket}, `LOGIN_IP_LIMIT`) and one per account address
 * (`LOGIN_ADDRESS_LIMIT`). The first stops one machine walking a list of
 * accounts; the second stops many machines sharing the work on one account.
 * While either is full the form answers 429 before the password is looked
 * at, for every address alike, so the answer says nothing about whether an
 * account exists.
 *
 * The address window is keyed by the database's own comparison of the
 * address ({@see UserRepository::mailCollationKey()}), so every spelling
 * that finds one account shares one window.
 *
 * An attempt that is let through takes a place in both windows until its
 * outcome is counted ({@see begin()}, {@see finish()}). Without that,
 * parallel requests would all see the last free place of a window and each
 * try a password. The password checks themselves still run side by side.
 *
 * A correct password clears the address window. It does not clear the
 * connection window: otherwise a guesser would sign in to an account of
 * their own between tries.
 */
final readonly class LoginThrottle
{
    /** A place taken by an attempt that never reported back is free again after this time. */
    private const OPEN_ATTEMPT_TTL_SECONDS = 30;
    /** The lock only guards reading and writing two counters, so it is free again at once. */
    private const LOCK_TTL_SECONDS = 5.0;
    private const LOCK_TRIES = 200;
    private const BUSY_RETRY_AFTER_SECONDS = 1;
    private const MAX_ADDRESS_LENGTH = 255;

    public function __construct(
        #[Autowire(service: 'limiter.login_ip')]
        private RateLimiterFactoryInterface $ipLimiter,
        #[Autowire(service: 'limiter.login_address')]
        private RateLimiterFactoryInterface $addressLimiter,
        private LockFactory $locks,
        #[Autowire(service: 'cache.rate_limiter')]
        private CacheItemPoolInterface $openAttempts,
        private UserRepository $users,
    ) {
    }

    /**
     * Let one attempt through. Every attempt that began must be handed to
     * {@see finish()}.
     *
     * @throws LoginRateLimited when a window is full, or its last places are
     *                          taken by attempts that are still open
     */
    public function begin(string $email, ?string $clientIp): LoginAttempt
    {
        $attempt = new LoginAttempt(AddressBucket::of($clientIp), $this->addressKey($email));
        $locks = $this->lock($attempt);
        try {
            $this->admit($this->ipLimiter, 'connection', $attempt->connectionKey);
            if (null !== $attempt->addressKey) {
                $this->admit($this->addressLimiter, 'address', $attempt->addressKey);
            }
            $this->changeOpen('connection', $attempt->connectionKey, 1);
            if (null !== $attempt->addressKey) {
                $this->changeOpen('address', $attempt->addressKey, 1);
            }
        } finally {
            self::release($locks);
        }

        return $attempt;
    }

    /**
     * Count the outcome and give the attempt's places back.
     *
     * @param ?bool $passwordAccepted true: the password was right; false: the
     *                                password check refused it; null: the
     *                                attempt ended before or apart from the
     *                                password check and counts for nothing
     */
    public function finish(LoginAttempt $attempt, ?bool $passwordAccepted): void
    {
        $locks = $this->lock($attempt);
        try {
            $this->changeOpen('connection', $attempt->connectionKey, -1);
            if (null !== $attempt->addressKey) {
                $this->changeOpen('address', $attempt->addressKey, -1);
            }
            if (false === $passwordAccepted) {
                $this->ipLimiter->create($attempt->connectionKey)->consume();
                if (null !== $attempt->addressKey) {
                    $this->addressLimiter->create($attempt->addressKey)->consume();
                }
            } elseif (true === $passwordAccepted && null !== $attempt->addressKey) {
                $this->addressLimiter->create($attempt->addressKey)->reset();
            }
        } finally {
            self::release($locks);
        }
    }

    /**
     * @throws LoginRateLimited
     */
    private function admit(RateLimiterFactoryInterface $limiter, string $kind, string $key): void
    {
        $state = $limiter->create($key)->consume(0);
        $free = $state->getRemainingTokens();
        if ($free <= 0) {
            throw new LoginRateLimited(max(1, $state->getRetryAfter()->getTimestamp() - time()));
        }
        if ($free - $this->open($kind, $key) <= 0) {
            throw new LoginRateLimited(self::BUSY_RETRY_AFTER_SECONDS);
        }
    }

    private function open(string $kind, string $key): int
    {
        $count = $this->openAttempts->getItem(self::openItem($kind, $key))->get();

        return is_int($count) ? max(0, $count) : 0;
    }

    private function changeOpen(string $kind, string $key, int $by): void
    {
        $item = $this->openAttempts->getItem(self::openItem($kind, $key));
        $count = $item->get();
        $item->set(max(0, (is_int($count) ? $count : 0) + $by));
        $item->expiresAfter(self::OPEN_ATTEMPT_TTL_SECONDS);
        $this->openAttempts->save($item);
    }

    private static function openItem(string $kind, string $key): string
    {
        return 'login_open_'.$kind.'_'.hash('sha256', $key);
    }

    /**
     * The locks of the attempt's two windows, always taken in the same
     * order. They are held only while the counters are read and written,
     * never during a password check.
     *
     * @return list<LockInterface>
     *
     * @throws LoginRateLimited when one stays taken
     */
    private function lock(LoginAttempt $attempt): array
    {
        $resources = ['login-connection-'.hash('sha256', $attempt->connectionKey)];
        if (null !== $attempt->addressKey) {
            $resources[] = 'login-address-'.$attempt->addressKey;
        }

        $held = [];
        foreach ($resources as $resource) {
            $lock = $this->locks->createLock($resource, self::LOCK_TTL_SECONDS);
            $acquired = false;
            for ($try = 1; $try <= self::LOCK_TRIES && !$acquired; ++$try) {
                $acquired = $lock->acquire();
            }
            if (!$acquired) {
                self::release($held);

                throw new LoginRateLimited(self::BUSY_RETRY_AFTER_SECONDS);
            }
            $held[] = $lock;
        }

        return $held;
    }

    /**
     * @param list<LockInterface> $locks
     */
    private static function release(array $locks): void
    {
        foreach (array_reverse($locks) as $lock) {
            $lock->release();
        }
    }

    private function addressKey(string $email): ?string
    {
        $email = mb_substr(trim($email), 0, self::MAX_ADDRESS_LENGTH);
        if ('' === $email) {
            return null;
        }

        return hash('sha256', $this->users->mailCollationKey($email) ?? mb_strtolower($email));
    }
}
