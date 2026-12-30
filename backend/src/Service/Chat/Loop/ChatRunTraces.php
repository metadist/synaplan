<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Run\RunStoreUnavailable;
use Psr\Log\LoggerInterface;

/**
 * What chat runs leave outside their rows: a checkpoint in Redis that holds
 * the whole conversation, and approvals that still wait. Only for runs whose
 * rows are gone.
 */
final readonly class ChatRunTraces
{
    public function __construct(
        private ChatRunApprovals $approvals,
        private ChatRunStore $store,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $runIds
     */
    public function erase(array $runIds): void
    {
        if ([] === $runIds) {
            return;
        }
        // The stop flag before the approvals: a unit at work asks for no new one then.
        $this->eraseCheckpoints($runIds);
        $this->approvals->closeOpen(...$runIds);
    }

    /**
     * The rows are gone also when Redis is away. Each further run would wait
     * for the connection again, so the first one that finds no store is the
     * last. A checkpoint that is left expires.
     *
     * @param list<string> $runIds
     */
    private function eraseCheckpoints(array $runIds): void
    {
        foreach ($runIds as $done => $runId) {
            try {
                $this->store->runs()->forget($runId);
            } catch (RunStoreUnavailable $e) {
                $this->logger->warning('Runs of deleted chats were not erased from Redis', ['runs' => \count($runIds) - $done, 'exception' => $e]);

                return;
            }
        }
    }
}
