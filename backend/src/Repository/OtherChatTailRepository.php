<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

/**
 * The "other chat" tail a turn may quote from: the last messages of the
 * person's most recently updated other chat.
 */
final readonly class OtherChatTailRepository
{
    private const EXCLUDED_SOURCES = ['widget', 'guest'];

    public function __construct(
        private EntityManagerInterface $em,
        private MessageRepository $messages,
    ) {
    }

    /**
     * Verbatim tail of the user's most recently updated other chat. Widget
     * and guest chats are never the source, and neither is a chat in a
     * project or a message that was written in one.
     *
     * @return list<Message> chronological (oldest first)
     */
    public function findRecentOtherChatTail(
        int $userId,
        int $excludeChatId,
        int $maxMessages = 8,
        int $maxTotalChars = 4000,
    ): array {
        $otherChatId = $this->em->createQueryBuilder()
            ->select('c.id')
            ->from(Chat::class, 'c')
            ->where('c.userId = :userId')
            ->andWhere('c.id != :excludeChatId')
            ->andWhere('c.source NOT IN (:excludedSources)')
            ->andWhere('c.projectId IS NULL')
            ->setParameter('userId', $userId)
            ->setParameter('excludeChatId', $excludeChatId)
            ->setParameter('excludedSources', self::EXCLUDED_SOURCES)
            ->orderBy('c.updatedAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR);

        $chatId = (int) ($otherChatId ?? 0);
        if ($chatId <= 0) {
            return [];
        }

        return array_values(array_filter(
            $this->messages->findChatHistory($userId, $chatId, $maxMessages, $maxTotalChars),
            static fn (Message $message): bool => null === $message->getMeta(MessageMeta::KEY_PROJECT),
        ));
    }
}
