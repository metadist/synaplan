<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\ChatRepository;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Project\ProjectMemoryWall;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;

/**
 * Every message stored while its chat is in a project, or in a chat several
 * people wrote in, carries the project mark, whichever path wrote it. The mark
 * stays when the chat leaves. One written while several people write there also
 * says so ({@see \App\Service\Chat\Shared\ChatWriters::mayGoOn()}).
 */
#[AsDoctrineListener(event: Events::prePersist)]
final readonly class ProjectMessageMarkListener
{
    public function __construct(
        private ProjectMemoryWall $wall,
        private SharedChats $shared,
        private ChatRepository $chats,
    ) {
    }

    public function prePersist(PrePersistEventArgs $event): void
    {
        $message = $event->getObject();
        if (!$message instanceof Message) {
            return;
        }
        $this->wall->mark($message);
        if (null === $message->getMeta(MessageMeta::KEY_PROJECT)) {
            return;
        }
        $this->followOwner($message);
        if ($this->shared->countsId($message->getChatId())) {
            $message->setMeta(MessageMeta::KEY_SHARED, '1');
        }
    }

    /** A person who left while their answer was written: it is stored with the chat, in the account of its new owner. */
    private function followOwner(Message $message): void
    {
        $chatId = (int) $message->getChatId();
        $ownerId = $this->chats->findOwnerIdsByChatId([$chatId])[$chatId] ?? null;
        if (null !== $ownerId) {
            $message->passTo($ownerId);
        }
    }
}
