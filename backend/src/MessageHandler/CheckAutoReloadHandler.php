<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\CheckAutoReloadMessage;
use App\Service\Billing\Reload\AutoReload;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Runs the check of {@see AutoReload} for one account.
 *
 * One check per account at a time: two usage rows of one account can reach
 * two workers at the same moment, and the second check has to see what the
 * first one did. The lock is waited for a short while, because the check of
 * the row that emptied the budget may be the last one that is asked for. A
 * check that finds nothing due is over within that wait. One that is still
 * running after it is charging, and then a second check has nothing to add.
 *
 * It never fails its message. A check that throws is logged and dropped,
 * so the queue does not repeat it, and a charge is never the result of a
 * retry of the queue. A reload the payment provider did not carry out is
 * asked for again by a message of its own, after the wait the check names:
 * an account whose budget is used up writes no usage row that would ask.
 */
#[AsMessageHandler]
final readonly class CheckAutoReloadHandler
{
    /** Longer than one check can take: at most five calls to the payment provider. */
    private const LOCK_SECONDS = 300;

    /** How long a check waits for the one that runs for the same account, and how often it looks. */
    private const WAIT_MILLISECONDS = 10000;
    private const LOOK_EVERY_MILLISECONDS = 200;

    public function __construct(
        private AutoReload $autoReload,
        private LockFactory $locks,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(CheckAutoReloadMessage $message): void
    {
        $retryInSeconds = null;
        $lock = $this->locks->createLock('auto-reload-'.$message->userId, self::LOCK_SECONDS);
        try {
            if (!$this->waitFor($lock)) {
                return;
            }
            $retryInSeconds = $this->autoReload->attempt($message->userId)->retryInSeconds;
        } catch (\Throwable $e) {
            $this->logger->error('Automatic reload check failed', ['user_id' => $message->userId, 'error' => $e->getMessage()]);
        } finally {
            $lock->release();
        }
        if (null === $retryInSeconds) {
            return;
        }
        // Outside the lock: a transport that runs the message at once would wait for it for ever.
        try {
            $this->bus->dispatch(new CheckAutoReloadMessage($message->userId), [new DelayStamp($retryInSeconds * 1000)]);
        } catch (\Throwable $e) {
            $this->logger->error('Automatic reload retry could not be queued', ['user_id' => $message->userId, 'error' => $e->getMessage()]);
        }
    }

    /** True when the lock is held by this check now. False when another check kept it for the whole wait. */
    private function waitFor(LockInterface $lock): bool
    {
        for ($waited = 0; $waited < self::WAIT_MILLISECONDS; $waited += self::LOOK_EVERY_MILLISECONDS) {
            if ($lock->acquire()) {
                return true;
            }
            usleep(self::LOOK_EVERY_MILLISECONDS * 1000);
        }

        return $lock->acquire();
    }
}
