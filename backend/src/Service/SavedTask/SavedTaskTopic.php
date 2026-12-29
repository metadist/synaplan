<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Prompt;
use App\Repository\AgentRepository;
use App\Repository\FileRepository;
use App\Repository\PromptMetaRepository;
use App\Repository\PromptRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\ShareRepository;
use App\Repository\WidgetRepository;
use App\Service\Iam\ResourceKind\AssistantKind;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The topic "Schedule this" makes for the task it saves. It holds the text of
 * the chat message the task repeats, and nobody chose to have it, so it goes
 * with the task: left behind, it stands in the list of topics and a new
 * question can be sorted into it.
 */
final readonly class SavedTaskTopic
{
    /** The name the button gives it: the prefix and the time in milliseconds. */
    private const NAME = '/^'.SavedTaskRunner::CHAT_INSTRUCTION_TOPIC_PREFIX.'\d{13}$/D';

    /** Every save of a topic in the app writes its model, also when that is the default. The button names none. */
    private const WRITTEN_BY_AN_EDIT = 'aiModel';

    public function __construct(
        private EntityManagerInterface $em,
        private PromptRepository $prompts,
        private PromptMetaRepository $promptMeta,
        private SavedTaskRepository $tasks,
        private ShareRepository $shares,
        private FileRepository $files,
        private AgentRepository $agents,
        private WidgetRepository $widgets,
    ) {
    }

    /** Deletes the topic of a deleted task, unless a person made it theirs or something else uses it. */
    public function removeAfter(int $promptId, int $ownerId): void
    {
        $prompt = $this->prompts->find($promptId);
        if (!$prompt instanceof Prompt
            || $prompt->getOwnerId() !== $ownerId
            || 1 !== preg_match(self::NAME, $prompt->getTopic())
            || null !== $this->promptMeta->findByPromptAndKey($promptId, self::WRITTEN_BY_AN_EDIT)
            || $this->isUsed($promptId, $prompt)
        ) {
            return;
        }
        foreach ($this->promptMeta->findByPrompt($promptId) as $meta) {
            $this->em->remove($meta);
        }
        $this->em->remove($prompt);
    }

    /** By another task (a copy in another account counts), by somebody it is shared with, for files, by an agent or a widget. */
    private function isUsed(int $promptId, Prompt $prompt): bool
    {
        $topic = $prompt->getTopic();
        $ownerId = $prompt->getOwnerId();

        return $this->tasks->anyUses($promptId, $topic)
            || [] !== $this->shares->findForResource(AssistantKind::KEY, (string) $promptId)
            || $this->files->existsForUserAndGroupKey($ownerId, AssistantKind::knowledgeFolder($topic))
            || null !== $this->agents->findByPromptIdAndOwner($promptId, $ownerId)
            || $this->widgets->count(['ownerId' => $ownerId, 'taskPromptTopic' => $topic]) > 0;
    }
}
