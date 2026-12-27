<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\CheckAutoReloadMessage;
use App\Service\Billing\Reload\AutoReload;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs the check of {@see AutoReload} for one account.
 *
 * It never fails its message. A check that throws is logged and dropped,
 * so the queue does not repeat it: the next usage row of the account asks
 * again, and a charge is never the result of a retry of the queue.
 */
#[AsMessageHandler]
final readonly class CheckAutoReloadHandler
{
    public function __construct(
        private AutoReload $autoReload,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(CheckAutoReloadMessage $message): void
    {
        try {
            $this->autoReload->check($message->userId);
        } catch (\Throwable $e) {
            $this->logger->error('Automatic reload check failed', ['user_id' => $message->userId, 'error' => $e->getMessage()]);
        }
    }
}
