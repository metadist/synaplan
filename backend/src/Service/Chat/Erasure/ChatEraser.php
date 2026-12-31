<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\ChatMessagePurge;
use App\Repository\ChatRepository;
use App\Repository\RunRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Erases chats inside the transaction of the caller. Each domain erases its
 * own rows ({@see ChatDataEraserInterface}); the chats go last.
 *
 * The chats' rows are locked first and until the commit. A message is stored
 * with a foreign key to its chat, so one that is on its way waits and then
 * finds no chat, instead of being stored without one. A worker that takes the
 * same lock before it writes ({@see ChatRepository::lockForWrite()}) waits
 * too. A row that names a chat without a foreign key can still be written
 * until the commit.
 *
 * Whoever calls this runs {@see ChatErasure::pendingCleanups()} after the
 * outermost commit, and repeats everything or nothing after a deadlock: the
 * database has taken back all of the transaction, not only this part.
 */
final readonly class ChatEraser
{
    /**
     * @param iterable<ChatDataEraserInterface> $erasers in erase order (tag priority)
     */
    public function __construct(
        #[AutowireIterator(ChatDataEraserInterface::TAG)]
        private iterable $erasers,
        private ChatRepository $chats,
        private ChatMessagePurge $messages,
        private RunRepository $runs,
        private LoadedChatEntities $loaded,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<int> $chatIds one that is gone or belongs to somebody else is left out
     */
    public function erase(int $ownerId, array $chatIds): ChatErasure
    {
        if (!$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('Chats are erased in a transaction, or a failure would leave half of one behind.');
        }

        $erasure = $this->collect($ownerId, $this->chats->lockOwned($ownerId, $chatIds));
        if ([] === $erasure->chatIds) {
            return $erasure;
        }

        $erasure->afterCommit(fn () => $this->loaded->forget($erasure->chatIds, $erasure->messageIds));
        foreach ($this->erasers as $eraser) {
            $eraser->erase($erasure);
        }
        $this->chats->deleteByIds($erasure->chatIds);

        return $erasure;
    }

    /**
     * @param list<int> $chatIds
     */
    private function collect(int $ownerId, array $chatIds): ChatErasure
    {
        $writers = $this->messages->lock($chatIds);

        return new ChatErasure(
            $ownerId,
            $chatIds,
            array_keys($writers),
            array_values(array_unique([$ownerId, ...array_values($writers)])),
            $this->runs->uuidsOfChats($chatIds),
        );
    }
}
