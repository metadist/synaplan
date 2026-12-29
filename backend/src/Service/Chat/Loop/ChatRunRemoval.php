<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use App\Service\Run\RunStoreUnavailable;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;

/**
 * A chat's runs go with the chat, wherever it is deleted and whoever asked
 * for them: a run holds the question it was asked and the notes it took, its
 * steps quote what its tools read, and its checkpoint in Redis holds all of
 * it. A run that waits for its person's answer would keep that checkpoint
 * alive without end. A run that still works stops at its next paid call.
 * What a run cost stays in the usage log. Listening on the entity covers
 * every path without each one knowing about runs.
 *
 * `preRemove`, because Doctrine has cleared the chat's ID by `postRemove`.
 */
#[AsEntityListener(event: Events::preRemove, method: 'forget', entity: Chat::class)]
final readonly class ChatRunRemoval
{
    public function __construct(
        private RunRepository $runs,
        private RunStepRepository $steps,
        private ChatRunApprovals $approvals,
        private ChatRunStore $store,
        private LoggerInterface $logger,
    ) {
    }

    public function forget(Chat $chat): void
    {
        $runIds = null === $chat->getId() ? [] : $this->runs->uuidsOfChat($chat->getId());
        if ([] === $runIds) {
            return;
        }
        // The runs first: a step is only kept while its run has a row.
        $this->runs->deleteByUuids($runIds);
        $this->steps->deleteForRuns($runIds);
        // Its stop flag before its approvals: a unit at work asks for no new one then.
        $this->eraseCheckpoints($runIds);
        $this->approvals->expireOpen(...$runIds);
    }

    /**
     * The chat is deleted also when Redis is away. Each further run would wait
     * for the connection again, so the first one that finds no store is the last.
     *
     * @param list<string> $runIds
     */
    private function eraseCheckpoints(array $runIds): void
    {
        foreach ($runIds as $done => $runId) {
            try {
                $this->store->runs()->forget($runId);
            } catch (RunStoreUnavailable $e) {
                $this->logger->warning('Runs were not erased from Redis with their chat', ['run_ids' => \array_slice($runIds, $done), 'exception' => $e]);

                return;
            }
        }
    }
}
