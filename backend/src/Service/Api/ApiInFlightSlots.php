<?php

declare(strict_types=1);

namespace App\Service\Api;

use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * At most {@see self::MAX_CONCURRENT} paid API requests of one account run at
 * the same time.
 *
 * The rate limit and the budget are counted from usage rows written after an
 * answer, so requests sent in parallel all pass the admission check before
 * the first one is charged. Holding one of a few slots per account bounds
 * that overshoot without moving metering.
 *
 * Each slot is a lock in the shared lock store, so the cap holds across
 * workers and nodes. A slot expires after {@see self::TTL_SECONDS} in case
 * its request never released it. {@see self::acquireNamed()} gives other
 * long-running requests (transcription streams) their own small pool.
 */
final readonly class ApiInFlightSlots
{
    public const MAX_CONCURRENT = 4;

    /** Longer than the 600 s upstream timeout of the slowest request. */
    public const TTL_SECONDS = 900;

    public function __construct(
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return LockInterface|true|null the held slot; true when the lock store
     *                                 is unreachable and the request runs
     *                                 without a slot; null when every slot is taken
     */
    public function acquire(int $userId): LockInterface|true|null
    {
        return $this->acquireNamed(sprintf('api-in-flight-%d', $userId), self::MAX_CONCURRENT, self::TTL_SECONDS);
    }

    /**
     * One of $max slots of the pool $pool, held for at most $ttl seconds.
     *
     * @return LockInterface|true|null as {@see self::acquire()}
     */
    public function acquireNamed(string $pool, int $max, int $ttl): LockInterface|true|null
    {
        try {
            for ($slot = 0; $slot < $max; ++$slot) {
                $lock = $this->locks->createLock(sprintf('%s-%d', $pool, $slot), $ttl);
                if ($lock->acquire()) {
                    return $lock;
                }
            }
        } catch (LockException $e) {
            // The rate limit and the budget still apply; refusing every paid
            // request while the lock store is down would take the API with it.
            $this->logger->warning('Concurrency cap skipped: the lock store is unreachable', [
                'pool' => $pool,
                'error' => $e->getMessage(),
            ]);

            return true;
        }

        return null;
    }
}
