<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use Doctrine\DBAL\ArrayParameterType;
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
     * project or a message that was written in one. A message whose memory
     * was changed or deleted since is left out: it states the old value.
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
            static fn (Message $message): bool => null === $message->getMeta(MessageMeta::KEY_PROJECT)
                && null === $message->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED),
        ));
    }

    /**
     * The messages among the given ids that a tail could have quoted: the
     * person's own, in a chat that is still theirs, under the same rules as
     * the tail. A message of another person or in a deleted chat is left out.
     *
     * @param list<int> $messageIds
     *
     * @return list<Message>
     */
    public function findQuotable(int $userId, array $messageIds): array
    {
        if ([] === $messageIds) {
            return [];
        }

        /** @var list<Message> $messages */
        $messages = $this->em->createQueryBuilder()
            ->select('m')
            ->from(Message::class, 'm')
            ->join('m.chat', 'c')
            ->where('m.id IN (:messageIds)')
            ->andWhere('m.userId = :userId')
            ->andWhere('c.userId = :userId')
            ->andWhere('c.source NOT IN (:excludedSources)')
            ->andWhere('c.projectId IS NULL')
            ->andWhere('NOT EXISTS (SELECT pm.id FROM '.MessageMeta::class.' pm WHERE pm.message = m AND pm.metaKey = :projectMark)')
            ->setParameter('messageIds', $messageIds)
            ->setParameter('userId', $userId)
            ->setParameter('excludedSources', self::EXCLUDED_SOURCES)
            ->setParameter('projectMark', MessageMeta::KEY_PROJECT)
            ->orderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $messages;
    }

    /**
     * Those messages of the person that cite a memory (`[Memory:ID]`) or
     * note the memories their turn had in the prompt. Most messages do
     * neither, so only the few that do are read.
     *
     * @param list<int> $messageIds
     *
     * @return list<Message>
     */
    public function findWrittenFromMemories(int $userId, array $messageIds): array
    {
        if ([] === $messageIds) {
            return [];
        }

        /** @var list<Message> $messages */
        $messages = $this->em->createQueryBuilder()
            ->select('m')
            ->from(Message::class, 'm')
            ->where('m.id IN (:messageIds)')
            ->andWhere('m.userId = :userId')
            ->andWhere('m.text LIKE :citation OR EXISTS (SELECT lm.id FROM '.MessageMeta::class.' lm WHERE lm.message = m AND lm.metaKey = :loaded)')
            ->setParameter('messageIds', $messageIds)
            ->setParameter('userId', $userId)
            ->setParameter('citation', '%[Memory%')
            ->setParameter('loaded', MessageMeta::KEY_MEMORIES_LOADED)
            ->getQuery()
            ->getResult();

        return $messages;
    }

    /**
     * What each of these messages notes about the memories its turn had in
     * the prompt ({@see MessageMeta::KEY_MEMORIES_LOADED}), in one query.
     *
     * @param list<int> $messageIds
     *
     * @return array<int, string> message id → the note
     */
    public function findMemoriesLoadedNotes(array $messageIds): array
    {
        if ([] === $messageIds) {
            return [];
        }

        $rows = $this->em->getConnection()->executeQuery(
            'SELECT BMESSAGEID, BMETAVALUE FROM BMESSAGEMETA WHERE BMETAKEY = :loaded AND BMESSAGEID IN (:messageIds)',
            ['loaded' => MessageMeta::KEY_MEMORIES_LOADED, 'messageIds' => $messageIds],
            ['messageIds' => ArrayParameterType::INTEGER],
        )->fetchAllKeyValue();

        $notes = [];
        foreach ($rows as $messageId => $note) {
            $notes[(int) $messageId] = (string) $note;
        }

        return $notes;
    }
}
