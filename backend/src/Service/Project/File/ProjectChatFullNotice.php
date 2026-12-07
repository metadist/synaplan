<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\MessageMetaRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "The project is full": a chat says so once (`03` §20.2). The first message
 * whose file found no room carries the mark; later files of the same chat
 * stay plain attachments without another word.
 */
final readonly class ProjectChatFullNotice
{
    public const SAID = '1';

    public function __construct(
        private MessageMetaRepository $metas,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return bool whether this message now carries the notice
     */
    public function once(Chat $chat, ?Message $message): bool
    {
        $chatId = $chat->getId();
        if (null === $chatId || !$message instanceof Message || null === $message->getId()) {
            return false;
        }
        if (null !== $this->metas->findMessageInChatByMeta($chatId, MessageMeta::KEY_PROJECT_FULL, self::SAID)) {
            return false;
        }
        $message->setMeta(MessageMeta::KEY_PROJECT_FULL, self::SAID);
        $this->em->flush();

        return true;
    }
}
