<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\SearchResult;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The rows of a deleted chat are gone, the objects a request or a worker has
 * loaded are not. Left managed, `find()` would still return the chat, and
 * something new that names it would be written on the next flush.
 */
final readonly class LoadedChatEntities
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * What names a message goes before the message, and the messages before
     * the chat: Doctrine takes a managed object that points at a forgotten
     * one for a mistake. An object that only stands for a row is not asked
     * for anything, because its row cannot be read any more.
     *
     * @param list<int> $chatIds
     * @param list<int> $messageIds
     */
    public function forget(array $chatIds, array $messageIds): void
    {
        $messages = $this->loaded(Message::class, $messageIds);
        $unitOfWork = $this->em->getUnitOfWork();
        foreach ([MessageMeta::class, SearchResult::class] as $class) {
            /** @var MessageMeta|SearchResult $row */
            foreach ($unitOfWork->getIdentityMap()[$class] ?? [] as $row) {
                if (!$this->em->isUninitializedObject($row) && \in_array($row->getMessage(), $messages, true)) {
                    $this->em->detach($row);
                }
            }
        }
        foreach ([...$messages, ...$this->loaded(Chat::class, $chatIds)] as $entity) {
            $this->em->detach($entity);
        }
    }

    /**
     * @param class-string $class
     * @param list<int>    $ids
     *
     * @return list<object>
     */
    private function loaded(string $class, array $ids): array
    {
        $unitOfWork = $this->em->getUnitOfWork();

        return array_values(array_filter(array_map(static fn (int $id): object|false => $unitOfWork->tryGetById($id, $class), $ids)));
    }
}
