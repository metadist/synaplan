<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Service\Iam\AccessGate;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\RAG\VectorSearchService;

/**
 * A passage a chat cites, for whoever may read that chat: its owner, or an
 * account the chat is shared with. The passage is read from the chat
 * owner's knowledge, and only when a message of the chat cites the chunk,
 * so a share opens what the answer showed and nothing else.
 */
final readonly class ChatPassageReader
{
    public function __construct(
        private ChatRepository $chatRepository,
        private MessageRepository $messageRepository,
        private VectorSearchService $vectorSearchService,
        private AccessGate $accessGate,
        private IamConfig $iamConfig,
    ) {
    }

    /**
     * @return array{chunkId: string, fileId: int, fileName: string|null, groupKey: string, text: string, startLine: int, endLine: int}|null null when the chat, the access or the citation is missing
     */
    public function read(User $viewer, int $chatId, string $chunkId): ?array
    {
        $chat = $this->chatRepository->find($chatId);
        if (!$chat instanceof Chat || !$this->mayRead($viewer, $chat)) {
            return null;
        }
        if (!$this->messageRepository->chatCitesChunk($chatId, $chunkId)) {
            return null;
        }

        return $this->vectorSearchService->passage($chat->getUserId(), $chunkId);
    }

    private function mayRead(User $viewer, Chat $chat): bool
    {
        $viewerId = (int) $viewer->getId();
        if ($chat->getUserId() === $viewerId) {
            return true;
        }
        if (!$this->iamConfig->isSharingEnabled($viewerId)) {
            return false;
        }

        return $this->accessGate->decide($viewer, ConversationKind::KEY, (string) $chat->getId(), Permission::Read);
    }
}
