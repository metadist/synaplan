<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Doctrine\ReadCommitted;
use App\Entity\Chat;
use App\Entity\ModerationBlock;
use App\Entity\Project;
use App\Repository\ChatRepository;
use App\Repository\ModerationBlockRepository;
use App\Repository\ProjectVisibilityRepository;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\ConversationFeedbackCleanup;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Moderation\ContentBlockedException;
use App\Service\Project\Brief\ProjectBriefDispatcher;
use App\Service\Project\ProjectException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A chat in a shared project is its author's alone until they share it with
 * the project (§0 #55). With the chat everybody sees its files and what was
 * read out of it (§0 #99). Taking the chat back hides the chat; what is on
 * the board and in the folder by then stays there.
 */
final readonly class ProjectChatSharing
{
    public function __construct(
        private ProjectPrivacy $privacy,
        private ProjectVisibilityRepository $visibility,
        private ProjectQuestionsInSight $questions,
        private ProjectOpening $opening,
        private ChatRepository $chats,
        private ModerationBlockRepository $blocks,
        private ProjectBriefDispatcher $brief,
        private ConversationFeedbackCleanup $feedback,
        private AuditLogWriter $audit,
        private EntityManagerInterface $em,
    ) {
    }

    /** @throws ProjectException 422 when nobody else is in the project, or the chat was removed from sharing */
    public function share(Project $project, Chat $chat): void
    {
        if ($this->isBlocked($chat)) {
            throw ProjectException::invalid(ContentBlockedException::CHAT_MESSAGE, ContentBlockedException::CODE);
        }
        $this->store($project, [$chat]);
    }

    /**
     * Every chat the person has in the project; one that was removed from
     * sharing stays out.
     *
     * @return int how many are shared now that were not
     */
    public function shareAllOf(Project $project, int $userId): int
    {
        /** @var list<Chat> $chats */
        $chats = $this->chats->findBy(['userId' => $userId, 'projectId' => (int) $project->getId(), 'projectShared' => false]);

        return $this->store($project, array_values(array_filter($chats, fn (Chat $chat): bool => !$this->isBlocked($chat))));
    }

    /** @throws ProjectException 404 when the chat is not the person's any more */
    public function takeBack(Project $project, Chat $chat): void
    {
        if (!$chat->isProjectShared()) {
            return;
        }
        $userId = $chat->getUserId();
        $isTaken = $this->em->wrapInTransaction(function () use ($chat, $userId): bool {
            // Its person left the project in the meantime: the chat stays there.
            if (!$this->chats->holdAnew($chat) || $chat->getUserId() !== $userId) {
                return false;
            }
            $chat->shareWithProject(false);
            $this->em->flush();

            return true;
        });
        if (!$isTaken) {
            throw ProjectException::notFound('Chat');
        }
        $this->audit->record($chat->getUserId(), 'project.chat.unshared', ConversationKind::KEY, (string) $chat->getId(), ['project' => $project->getUuid()]);
        $this->writeAnew($project, [$chat]);
        $this->feedback->withdrawDerivedFromChat($chat);
    }

    /** @param list<Chat> $chats */
    private function store(Project $project, array $chats): int
    {
        $this->assertShared($project);
        $fresh = ReadCommitted::during($this->em->getConnection(), fn (): array => $this->em->wrapInTransaction(function () use ($project, $chats): array {
            $held = $this->privacy->hold($project);
            $this->assertShared($held);
            $projectId = (int) $held->getId();
            $fresh = [];
            foreach ($chats as $chat) {
                if (!$this->chats->holdAnew($chat)) {
                    continue;
                }
                // Moved or shared in the meantime.
                if ($chat->getProjectId() !== $projectId || $chat->isProjectShared()) {
                    continue;
                }
                $chat->shareWithProject(true);
                $this->em->flush();
                $this->visibility->showWhatChatBrought($projectId, (int) $chat->getId(), $chat->getUserId());
                $fresh[] = $chat;
            }
            if ([] !== $fresh) {
                $this->questions->keepOnlyWhatEverybodySees($projectId);
            }

            return $fresh;
        }));
        foreach ($fresh as $chat) {
            $this->audit->record($chat->getUserId(), 'project.chat.shared', ConversationKind::KEY, (string) $chat->getId(), ['project' => $project->getUuid()]);
        }
        if ([] !== $fresh) {
            $this->writeAnew($project, $fresh);
            $this->opening->writeStatusAnew($project);
        }

        return \count($fresh);
    }

    /**
     * The brief is written from the shared chats of the owner.
     *
     * @param list<Chat> $chats
     */
    private function writeAnew(Project $project, array $chats): void
    {
        foreach ($chats as $chat) {
            if ($chat->getUserId() === $project->getUserId()) {
                $this->brief->afterChatLeft((int) $project->getId(), $chat->getUserId());

                return;
            }
        }
    }

    private function assertShared(Project $project): void
    {
        if (!$this->privacy->isShared($project)) {
            throw ProjectException::invalid('Nobody else is in this project yet', ProjectException::NOT_SHARED);
        }
    }

    private function isBlocked(Chat $chat): bool
    {
        return $this->blocks->isBlocked(ModerationBlock::CONTENT_TYPE_CHAT, (int) $chat->getId());
    }
}
