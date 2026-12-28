<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Repository\UserRepository;
use App\Service\Billing\PremiumFeatureGate;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The check of {@see AutoReload} for every account that switched the
 * automatic reload on, asked for by the scheduler.
 *
 * A usage row asks for the check of its account on the `async_index` queue
 * ({@see AutoReloadTrigger}). The scheduler asks for all of them once a
 * minute through {@see \App\Command\SweepAutoReloadsCommand}. So an install
 * whose queue worker does not run reloads all the same, and so does an
 * account whose check the queue lost, or whose last attempt was given up
 * and waits for the next one.
 *
 * Nothing is decided here. Whether a reload is due, and every rule that
 * stops one, is {@see AutoReload::attempt()}; it is the same check, under
 * the same lock per account, whoever asks.
 */
final readonly class AutoReloadSweep
{
    /** How many accounts one page of the sweep reads. */
    public const PAGE_SIZE = 200;

    public function __construct(
        private UserRepository $users,
        private ReloadLimits $limits,
        private PremiumFeatureGate $gate,
        private AutoReload $autoReload,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    /** Whether this install reloads any account without a click now. Off costs the sweep no query on the accounts. */
    public function isOn(): bool
    {
        return $this->limits->startsAutomaticReloads() && $this->gate->isCostBudgetEnforced();
    }

    /**
     * The next page of accounts that switched the automatic reload on, by
     * id, after $afterId. A page shorter than {@see PAGE_SIZE} is the last.
     *
     * @return list<int>
     */
    public function accountsAfter(int $afterId): array
    {
        return $this->users->idsWithAutoReloadOnAfter($afterId, self::PAGE_SIZE);
    }

    /**
     * Runs the check for one account. True when a reload was started. An
     * account whose check runs elsewhere at this moment is left to that
     * check, and a check that throws is logged and counts as none.
     */
    public function check(int $userId): bool
    {
        $lock = $this->locks->createLock(AutoReload::LOCK_PREFIX.$userId, AutoReload::LOCK_SECONDS);
        if (!$lock->acquire()) {
            return false;
        }
        try {
            return null !== $this->autoReload->attempt($userId)->outcome;
        } catch (\Throwable $e) {
            $this->logger->error('Automatic reload check failed', ['user_id' => $userId, 'error' => $e->getMessage()]);

            return false;
        } finally {
            $lock->release();
        }
    }
}
