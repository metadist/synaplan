<?php

declare(strict_types=1);

namespace App\Service\Digest;

use App\Entity\MessageDigest;
use App\Entity\MessageMeta;
use App\Repository\MessageDigestRepository;
use App\Repository\MessageRepository;
use App\Service\VectorSearch\QdrantClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Housekeeping for the message digest index (Sprint 5).
 *
 * Two invariants are enforced here:
 *  - a user never holds more than `DIGEST.MAX_PER_USER` ACTIVE digests
 *    (oldest-by-source-date entries are deactivated first), and
 *  - deleting a long-term memory entry deactivates its digests so
 *    `[Message:ID]` references into it stop resolving and its vectors
 *    leave the search index. The same holds for the message a memory was
 *    taken from, once that memory is changed or deleted, and for a chat that
 *    passes to somebody else. The digests of a deleted chat are deleted.
 *
 * MariaDB is authoritative: the DB soft-delete always happens; the Qdrant
 * point deletes are best-effort. Search drops a hit unless BMESSAGEDIGESTS
 * still has an active row for it, and `app:digest:reindex` removes the point.
 */
final readonly class MessageDigestMaintenance
{
    /** Prune in slices so one badly-over-cap user cannot hold a request or job hostage. */
    private const PRUNE_SLICE = 500;

    public function __construct(
        private MessageDigestRepository $digestRepository,
        private MessageDigestConfig $config,
        private QdrantClientInterface $qdrantClient,
        private LoggerInterface $logger,
        private MessageRepository $messageRepository,
    ) {
    }

    /**
     * Deactivate the oldest active digests above the per-user cap.
     *
     * @return int number of digests pruned
     */
    public function pruneOverflow(int $userId): int
    {
        $cap = $this->config->getMaxPerUser();
        $active = $this->digestRepository->countActiveForUser($userId);
        $overflow = $active - $cap;

        if ($overflow <= 0) {
            return 0;
        }

        $pruned = 0;
        while ($overflow > 0) {
            $slice = $this->digestRepository->findOldestActive($userId, min($overflow, self::PRUNE_SLICE));
            if ([] === $slice) {
                break;
            }

            $ids = array_map(static fn ($d): int => $d->getId(), $slice);
            $this->digestRepository->deactivateByIds($ids);
            $this->deletePoints($userId, $ids);

            $pruned += count($ids);
            $overflow -= count($ids);
        }

        $this->logger->info('Message digest prune: user over cap, oldest entries deactivated', [
            'user_id' => $userId,
            'cap' => $cap,
            'pruned' => $pruned,
        ]);

        return $pruned;
    }

    /**
     * The chats are being deleted: their digests lose the title at once and
     * are found no more. {@see self::deleteForgotten()} follows the commit.
     *
     * @param list<int> $chatIds
     *
     * @return array<int, int> whose digests these are, by digest id
     */
    public function forgetChats(array $chatIds): array
    {
        return $this->digestRepository->forgetTitlesOfChats($chatIds);
    }

    /**
     * As {@see self::forgetChats()}, for digests that are known already.
     *
     * @param list<int> $digestIds
     */
    public function forget(array $digestIds): void
    {
        $this->digestRepository->forgetTitles($digestIds);
    }

    /**
     * Deletes the points of forgotten digests, and then the rows. A point
     * holds the title too, and `app:digest:reindex --all-users` finds one that
     * could not be deleted by its row, so that row stays, without the title,
     * until the nightly job comes by. Qdrant that is away for one person is
     * away for all, and each try would wait for it again.
     *
     * @param array<int, int> $owners whose digests these are, by digest id
     *
     * @return int how many rows went
     */
    public function deleteForgotten(array $owners): int
    {
        $deleted = 0;
        foreach (array_unique($owners) as $userId) {
            $digestIds = array_keys($owners, $userId, true);
            if (!$this->deletePoints($userId, $digestIds)) {
                break;
            }
            $deleted += $this->digestRepository->deleteForgotten($digestIds);
        }

        return $deleted;
    }

    /**
     * Deactivates every digest of these chats. Their points are the caller's
     * to delete ({@see self::deletePoints()}), once the rows are committed.
     *
     * @param list<int> $chatIds
     *
     * @return list<int> the digests deactivated
     */
    public function deactivateRowsOfChats(int $userId, array $chatIds): array
    {
        $ids = $this->digestRepository->findActiveIdsByChats($userId, $chatIds);
        if ([] === $ids) {
            return [];
        }
        $this->digestRepository->deactivateByIds($ids);

        $this->logger->info('Message digests of chats deactivated', [
            'user_id' => $userId,
            'chat_ids' => $chatIds,
            'count' => count($ids),
        ]);

        return $ids;
    }

    /**
     * Deactivate one active digest owned by this user and drop its point.
     * Unknown, foreign and already inactive ids are a miss.
     */
    public function deactivateOwned(int $userId, int $digestId): bool
    {
        $ownedId = $this->digestRepository->findActiveOwnedId($userId, $digestId);
        if (null === $ownedId) {
            return false;
        }

        $this->digestRepository->deactivateByIds([$ownedId]);
        $this->deletePoints($userId, [$ownedId]);

        return true;
    }

    /**
     * A memory taken from this message was changed or deleted, so the message
     * states what no longer holds (#3527). It is marked: the digest job and
     * the other-chat tail pass a marked message by, also one that has no
     * digest yet. The digest it has leaves the index. A message that is gone
     * or belongs to another account is a miss.
     */
    public function retireSupersededMessage(int $userId, int $messageId): bool
    {
        $message = $this->messageRepository->find($messageId);
        if (null === $message || $message->getUserId() !== $userId) {
            return false;
        }

        if (null === $message->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED)) {
            $message->setMeta(MessageMeta::KEY_MEMORY_SUPERSEDED, '1');
            $this->messageRepository->save($message);
        }

        $ids = array_map(
            static fn (MessageDigest $digest): int => $digest->getId(),
            $this->digestRepository->findActiveByUserAndMessageIds($userId, [$messageId]),
        );
        if ([] !== $ids) {
            $this->digestRepository->deactivateByIds($ids);
            $this->deletePoints($userId, $ids);
        }

        $this->logger->info('Message of a changed memory retired from older context', [
            'user_id' => $userId,
            'message_id' => $messageId,
            'digests' => count($ids),
        ]);

        return true;
    }

    /**
     * Deactivate every active digest of this user and drop the points.
     *
     * Walks the table in {@see self::PRUNE_SLICE} pages so a user with
     * thousands of entries does not issue one Qdrant call per row.
     *
     * @return int number of digests deactivated
     */
    public function deactivateAllActive(int $userId): int
    {
        $deleted = 0;
        $afterId = 0;

        while (true) {
            $slice = $this->digestRepository->findActiveForUserAfterId($userId, $afterId, self::PRUNE_SLICE);
            if ([] === $slice) {
                break;
            }

            $ids = array_map(static fn (MessageDigest $digest): int => $digest->getId(), $slice);
            $nextAfterId = max($ids);
            if ($nextAfterId <= $afterId) {
                break;
            }
            $afterId = $nextAfterId;

            $deleted += $this->digestRepository->deactivateByIds($ids);
            $this->deletePoints($userId, $ids);
        }

        if ($deleted > 0) {
            $this->logger->info('Message digests deactivated for user', [
                'user_id' => $userId,
                'count' => $deleted,
            ]);
        }

        return $deleted;
    }

    /**
     * Best effort: a point that stays is dropped by every search, because its
     * row is not active any more.
     *
     * @param list<int> $digestIds
     *
     * @return bool false when the points may still be there
     */
    public function deletePoints(int $userId, array $digestIds): bool
    {
        if ([] === $digestIds) {
            return true;
        }

        $pointIds = [];
        foreach ($digestIds as $digestId) {
            $pointIds[] = MessageDigestService::qdrantPointId($userId, $digestId);
        }

        try {
            $this->qdrantClient->deleteDigests($pointIds);
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to delete digest points from Qdrant (rows already deactivated)', [
                'user_id' => $userId,
                'count' => count($digestIds),
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }
}
