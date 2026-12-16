<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Service\Iam\AccessGate;
use App\Service\Iam\ConversationCopyService;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\RAG\VectorSearchService;

/**
 * A passage a chat cites, for whoever may read that chat: its owner, or an
 * account the chat is shared with. The passage is read from the chat
 * owner's knowledge, and only when a message of the chat cites the chunk,
 * so a share opens what the answer showed and nothing else. A copy made
 * with "continue as copy" reads its passages through the chat it came from.
 */
final readonly class ChatPassageReader
{
    /** A copy of a copy is followed this far, never in a loop. */
    private const MAX_COPY_HOPS = 3;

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
        return $this->readThrough($viewer, $chatId, $chunkId, 0);
    }

    /**
     * @return array{chunkId: string, fileId: int, fileName: string|null, groupKey: string, text: string, startLine: int, endLine: int}|null
     */
    private function readThrough(User $viewer, int $chatId, string $chunkId, int $hops): ?array
    {
        $chat = $this->chatRepository->find($chatId);
        if (!$chat instanceof Chat || !$this->mayRead($viewer, $chat)) {
            return null;
        }
        if (!$this->messageRepository->chatCitesChunk($chatId, $chunkId)) {
            return null;
        }

        $passage = $this->vectorSearchService->passage($chat->getUserId(), $chunkId);
        if (null !== $passage || $hops >= self::MAX_COPY_HOPS) {
            return $passage;
        }

        // A copy of a shared chat cites the original owner's files: read them
        // through the original, which checks that the share still holds.
        $sourceChatId = $this->copiedFrom($chatId);

        return null === $sourceChatId ? null : $this->readThrough($viewer, $sourceChatId, $chunkId, $hops + 1);
    }

    private function copiedFrom(int $chatId): ?int
    {
        foreach ($this->messageRepository->findBy(['chatId' => $chatId]) as $message) {
            $value = $message->getMeta(ConversationCopyService::SOURCE_CHAT_META);
            if (null !== $value && ctype_digit($value) && (int) $value !== $chatId) {
                return (int) $value;
            }
        }

        return null;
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
