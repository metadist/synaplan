<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\SavedTask;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\ShareRepository;
use App\Service\Iam\ResourceKind\SavedTaskKind;
use Doctrine\ORM\EntityManagerInterface;

/** Deletes a saved task with its runs, its shares and the topic that was made for it. */
final readonly class SavedTaskDeletion
{
    public function __construct(
        private EntityManagerInterface $em,
        private SavedTaskRepository $tasks,
        private SavedTaskRunRepository $runs,
        private ShareRepository $shares,
        private SavedTaskTopic $topic,
    ) {
    }

    public function delete(SavedTask $task): void
    {
        $this->em->wrapInTransaction(function () use ($task): void {
            $id = (int) $task->getId();
            $this->shares->deleteByResource(SavedTaskKind::KEY, (string) $id);
            $this->runs->deleteForTask($id);
            $this->tasks->remove($task);
            $this->topic->removeAfter($task->getPromptId(), $task->getOwnerId());
        });
    }
}
