<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Repository\FileRepository;
use App\Repository\PromptMetaRepository;
use App\Repository\PromptRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\ShareRepository;
use App\Service\Iam\ResourceKind\AssistantKind;
use App\Service\Iam\ResourceKind\SavedTaskKind;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a saved task with its runs, its shares and the topic "Schedule
 * this" made for it. That topic holds the text of the chat message the task
 * repeats, and nobody chose to have it, so it does not stay behind in the
 * list of topics. A topic that is used otherwise stays: another task runs on
 * it (a copy in another account counts), it is shared, or it has files.
 */
final readonly class SavedTaskDeletion
{
    /** The topic "Schedule this" gives an instruction: the prefix and the time in milliseconds. */
    private const OWN_TOPIC = '/^'.SavedTaskRunner::CHAT_INSTRUCTION_TOPIC_PREFIX.'\d{13}$/D';

    public function __construct(
        private EntityManagerInterface $em,
        private SavedTaskRepository $tasks,
        private SavedTaskRunRepository $runs,
        private ShareRepository $shares,
        private PromptRepository $prompts,
        private PromptMetaRepository $promptMeta,
        private FileRepository $files,
    ) {
    }

    public function delete(SavedTask $task): void
    {
        $this->em->wrapInTransaction(function () use ($task): void {
            $id = (int) $task->getId();
            $this->shares->deleteByResource(SavedTaskKind::KEY, (string) $id);
            $this->runs->deleteForTask($id);
            $this->tasks->remove($task);
            $this->removeOwnTopic($task);
        });
    }

    private function removeOwnTopic(SavedTask $task): void
    {
        $prompt = $this->prompts->find($task->getPromptId());
        if (!$prompt instanceof Prompt
            || $prompt->getOwnerId() !== $task->getOwnerId()
            || 1 !== preg_match(self::OWN_TOPIC, $prompt->getTopic())
            || $this->tasks->runsOnPrompt($task->getPromptId())
            || [] !== $this->shares->findForResource(AssistantKind::KEY, (string) $prompt->getId())
            || $this->files->existsForUserAndGroupKey($prompt->getOwnerId(), AssistantKind::knowledgeFolder($prompt->getTopic()))
        ) {
            return;
        }
        foreach ($this->promptMeta->findByPrompt((int) $prompt->getId()) as $meta) {
            $this->em->remove($meta);
        }
        $this->em->remove($prompt);
    }
}
