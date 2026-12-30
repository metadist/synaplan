<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\UserMemoryRepository;
use App\Service\VectorSearch\QdrantClientInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Feedback others gave on answers in the chat. It paraphrases an answer they
 * could read only as long as the chat was shared with them, so it must not
 * outlive the chat (#2068). The owner's own memories and feedback stay: they
 * have their page, where the owner deletes them.
 */
#[AsTaggedItem(priority: 90)]
final readonly class ChatFeedbackEraser implements ChatDataEraserInterface
{
    public function __construct(
        private UserMemoryRepository $memories,
        private QdrantClientInterface $qdrant,
        private LoggerInterface $logger,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $entries = $this->memories->deleteFeedbackReferencingMessages($erasure->messageIds, $erasure->ownerId);
        if ([] === $entries) {
            return;
        }
        $this->logger->info('Feedback on a deleted conversation is withdrawn', ['entries' => \count($entries)]);
        foreach ($entries as $entry) {
            $erasure->afterCommit(fn () => $this->deletePoint(sprintf('mem_%d_%d', $entry['userId'], $entry['id']), $entry['namespace']));
        }
    }

    private function deletePoint(string $pointId, ?string $namespace): void
    {
        if (!$this->qdrant->isAvailable()) {
            $this->logger->warning('Feedback deleted from SQL but Qdrant index is unavailable', ['point_id' => $pointId]);

            return;
        }
        $this->qdrant->deleteMemory($pointId, $namespace);
    }

    public static function covers(): array
    {
        return [];
    }
}
