<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Repository\ComputeRunRepository;
use App\Service\Compute\ComputeClient;
use App\Service\Compute\ComputeWorkspaceService;
use Psr\Log\LoggerInterface;

/**
 * Stops the script a run is waiting for, the moment its person stops the
 * run. The unit that waits for the script holds the run until the script
 * ends; without this a stopped run would go on computing, and be paid for,
 * for as long as the script may take. The sandbox ends the script, the
 * waiting unit sees it within a moment and the run ends as stopped.
 */
final readonly class ChatRunCodeStop
{
    public function __construct(
        private ComputeRunRepository $scripts,
        private ComputeClient $sandbox,
        private LoggerInterface $logger,
    ) {
    }

    /** @return int how many scripts the sandbox was asked to end */
    public function stop(ChatRunState $state): int
    {
        $messages = array_values(array_unique(array_filter(
            [$state->replyMessageId, $state->incomingMessageId],
            static fn (?int $id): bool => null !== $id && $id > 0,
        )));
        $asked = 0;
        foreach ($this->scripts->findRunningOfMessages($state->userId, ChatRunCode::INVOKED_VIA, $messages) as $script) {
            try {
                $this->sandbox->cancel(ComputeWorkspaceService::ownerString($state->userId), $script->getRunId());
                ++$asked;
            } catch (\Throwable $e) {
                // The script still ends at its time limit; the stop of the run itself must not fail on it.
                $this->logger->warning('ChatRunCodeStop: the sandbox did not end a script', ['run_id' => $state->runId, 'error' => $e->getMessage()]);
            }
        }

        return $asked;
    }
}
