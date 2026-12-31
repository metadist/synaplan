<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\SavedTask;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\ShareRepository;
use App\Service\Agent\AgentTriggerDraft;
use App\Service\Iam\ResourceKind\SavedTaskKind;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a saved task with its runs, its shares and the topic that was made
 * for it. The schedule or mail rule of an agent that it carried out is turned
 * off on the agent, so that the next publish does not bring the task back.
 */
final readonly class SavedTaskDeletion
{
    public function __construct(
        private EntityManagerInterface $em,
        private SavedTaskRepository $tasks,
        private SavedTaskRunRepository $runs,
        private ShareRepository $shares,
        private SavedTaskTopic $topic,
        private AgentTriggerDraft $agentTriggers,
    ) {
    }

    public function delete(SavedTask $task): void
    {
        $this->em->wrapInTransaction(function () use ($task): void {
            $id = (int) $task->getId();
            $this->agentTriggers->turnOff($task);
            $this->shares->deleteByResource(SavedTaskKind::KEY, (string) $id);
            $this->runs->deleteForTask($id);
            $this->tasks->remove($task);
            $this->topic->removeAfter($task->getPromptId(), $task->getOwnerId());
        });
    }
}
