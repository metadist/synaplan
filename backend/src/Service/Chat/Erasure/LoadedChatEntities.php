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
     * one for a mistake.
     *
     * @param list<int> $chatIds
     */
    public function forget(array $chatIds): void
    {
        $chats = array_flip($chatIds);
        $messages = [];
        foreach ($this->loaded(Message::class) as $message) {
            $chatId = $message->getChat()?->getId() ?? $message->getChatId();
            if (null !== $chatId && isset($chats[$chatId])) {
                $messages[spl_object_id($message)] = $message;
            }
        }
        foreach ([...$this->loaded(MessageMeta::class), ...$this->loaded(SearchResult::class)] as $row) {
            $message = $row->getMessage();
            if (null !== $message && isset($messages[spl_object_id($message)])) {
                $this->em->detach($row);
            }
        }
        foreach ($messages as $message) {
            $this->em->detach($message);
        }
        foreach ($this->loaded(Chat::class) as $chat) {
            if (isset($chats[(int) $chat->getId()])) {
                $this->em->detach($chat);
            }
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function loaded(string $class): array
    {
        /** @var array<string, T> $entities */
        $entities = $this->em->getUnitOfWork()->getIdentityMap()[$class] ?? [];

        return array_values($entities);
    }
}
