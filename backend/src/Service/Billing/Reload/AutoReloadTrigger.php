<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;
use App\Message\CheckAutoReloadMessage;
use App\Service\Usage\UsageRecorded;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Asks for an automatic-reload check after a usage row was written.
 *
 * It runs inside the request that spent the money, so it does two things
 * and no more. It reads the switch the person stored, from the account the
 * event carries, without a query. For an account that switched the
 * automatic reload on it queues {@see CheckAutoReloadMessage}; every other
 * account costs nothing here. Whether a reload is due is decided in the
 * worker, by {@see AutoReload}, on what is stored then.
 *
 * A person who switches the automatic reload on asks for a check as well
 * ({@see afterConsent()}): their budget may be low already, and no usage
 * row follows while a used-up budget refuses every turn.
 *
 * It never throws into the code that recorded the usage.
 */
final readonly class AutoReloadTrigger
{
    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function onUsageRecorded(UsageRecorded $event): void
    {
        if (true === (ReloadSettings::stored($event->user)['auto'] ?? null)) {
            $this->ask($event->user->getId());
        }
    }

    /**
     * Asks for a check for an account whose person agreed to the automatic
     * reload a moment ago, or chose another amount for it.
     */
    public function afterConsent(User $user): void
    {
        $this->ask($user->getId());
    }

    private function ask(?int $userId): void
    {
        if (null === $userId) {
            return;
        }
        try {
            $this->bus->dispatch(new CheckAutoReloadMessage($userId));
        } catch (\Throwable $e) {
            $this->logger->error('Automatic reload check could not be queued', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }
}
