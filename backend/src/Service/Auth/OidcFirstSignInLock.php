<?php

declare(strict_types=1);

namespace App\Service\Auth;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * First sign-ins of one person, one at a time.
 *
 * Two that overlap (a double click, two tabs, an app's parallel first
 * requests) would both find no account, and the second would fail on the
 * first one's email. What runs under the lock looks the account up again,
 * so the second signs in to the account the first made.
 *
 * The lock is the shared one, not a lock of the database: the two requests
 * may be served by two web nodes, each with its own database node.
 */
final readonly class OidcFirstSignInLock
{
    /** A holder that died gives the subject back after this, in a store that expires. */
    private const TTL_SECONDS = 10.0;

    /** Nobody waits longer for a turn, however many are ahead. */
    private const WAIT_SECONDS = 10;

    private const RETRY_SECONDS = 0.05;

    public function __construct(
        private LockFactory $locks,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Without a turn in time, or without a lock store, the sign-in runs all
     * the same, and the unique keys of the account and its identity decide.
     *
     * @template T
     *
     * @param \Closure(): T $signIn
     *
     * @return T
     */
    public function run(string $source, string $sub, \Closure $signIn): mixed
    {
        $lock = $this->locks->createLock('oidc_first_sign_in_'.hash('sha256', $source."\0".$sub), self::TTL_SECONDS, false);
        $held = $this->acquire($lock, $source);
        try {
            return $signIn();
        } finally {
            if ($held) {
                $this->release($lock, $source);
            }
        }
    }

    private function acquire(LockInterface $lock, string $source): bool
    {
        $deadline = $this->clock->now()->modify('+'.self::WAIT_SECONDS.' seconds');
        $failure = null;
        try {
            do {
                if ($lock->acquire()) {
                    return true;
                }
                $this->clock->sleep(self::RETRY_SECONDS);
            } while ($this->clock->now() < $deadline);
        } catch (LockException $e) {
            $failure = $e;
        }
        $this->logger->warning('OIDC first sign-in runs without its lock', ['source' => $source, 'exception' => $failure]);

        return false;
    }

    /** A lock that cannot be given back expires; the sign-in is done. */
    private function release(LockInterface $lock, string $source): void
    {
        try {
            $lock->release();
        } catch (LockException $e) {
            $this->logger->warning('The lock of an OIDC first sign-in was not given back', ['source' => $source, 'exception' => $e]);
        }
    }
}
