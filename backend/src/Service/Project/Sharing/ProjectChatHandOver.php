<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Chat;
use App\Message\SearchIndexMessage;
use App\Repository\ChatRepository;
use App\Repository\ProjectLeaverRepository;
use App\Repository\ShareRepository;
use App\Service\Digest\MessageDigestMaintenance;
use App\Service\File\OgImageService;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\SmartSearch\Index\Source\ChatDocumentSource;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What becomes of the chats a person has in a project they are no longer in
 * (§0 #235): one they shared stays there and passes to the owner of the
 * project, with every message under the name of who wrote it. The others go
 * with the person as ordinary chats.
 */
final readonly class ProjectChatHandOver
{
    public function __construct(
        private ProjectLeaverRepository $rows,
        private ChatRepository $chats,
        private ShareRepository $shares,
        private MessageDigestMaintenance $digests,
        private OgImageService $ogImages,
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * Within a transaction that holds the project.
     *
     * @return list<\Closure(): void> what is left to do after the commit, one for each chat that belongs to the owner now
     */
    public function settle(int $projectId, int $userId, int $ownerId): array
    {
        /** @var list<Chat> $chats */
        $chats = $this->chats->findBy(['userId' => $userId, 'projectId' => $projectId]);
        $passed = [];
        foreach ($chats as $chat) {
            // Moved to another project in the meantime: it left by itself.
            if (!$this->chats->holdAnew($chat) || $chat->getProjectId() !== $projectId || $chat->getUserId() !== $userId) {
                continue;
            }
            if ($chat->isProjectShared()) {
                $passed[] = $chat;
            } else {
                $chat->setProjectId(null);
            }
        }
        $this->em->flush();
        $after = [];
        foreach ($passed as $chat) {
            $chatId = (int) $chat->getId();
            $picture = $chat->getOgImagePath();
            // Whom the person let in one by one, they let into their own chat.
            $this->shares->deleteByResource(ConversationKind::KEY, (string) $chatId);
            $digests = $this->digests->deactivateRowsOfChats($userId, [$chatId]);
            $this->rows->handOver($chatId, $ownerId);
            $this->em->refresh($chat);
            $after[] = fn () => $this->finish($chatId, $userId, $ownerId, $picture, $digests);
        }

        return $after;
    }

    /**
     * What a rollback could not bring back, and the search.
     *
     * @param string|null $picture the preview of the link the person handed out
     * @param list<int>   $digests
     */
    private function finish(int $chatId, int $userId, int $ownerId, ?string $picture, array $digests): void
    {
        if (null !== $picture && '' !== $picture) {
            $this->ogImages->deleteStoredImage($picture);
        }
        $this->digests->deletePoints($userId, $digests);
        $this->bus->dispatch(new SearchIndexMessage(ChatDocumentSource::KIND, $userId, (string) $chatId));
        $this->bus->dispatch(new SearchIndexMessage(ChatDocumentSource::KIND, $ownerId, (string) $chatId));
    }
}
