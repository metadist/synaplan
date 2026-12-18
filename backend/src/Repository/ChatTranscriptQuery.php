<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;

/**
 * The messages a chat shows: its history page by page, its count, and the
 * whole chat behind a share link or a guest session. Hidden rows (the request behind "Continue
 * response") stay out of all of them.
 */
final readonly class ChatTranscriptQuery
{
    public function __construct(
        private MessageRepository $messages,
    ) {
    }

    /**
     * @return list<Message> newest first
     */
    public function page(int $chatId, int $limit, int $offset): array
    {
        /** @var list<Message> $page */
        $page = $this->messages->createQueryBuilder('m')
            ->where('m.chatId = :chatId')
            ->andWhere('m.status <> :hidden')
            ->setParameter('chatId', $chatId)
            ->setParameter('hidden', Message::STATUS_HIDDEN)
            ->orderBy('m.unixTimestamp', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $page;
    }

    /**
     * The whole chat, oldest first, as a share link or a guest reload shows it.
     *
     * @return list<Message>
     */
    public function all(int $chatId): array
    {
        /** @var list<Message> $all */
        $all = $this->messages->createQueryBuilder('m')
            ->where('m.chatId = :chatId')
            ->andWhere('m.status <> :hidden')
            ->setParameter('chatId', $chatId)
            ->setParameter('hidden', Message::STATUS_HIDDEN)
            ->orderBy('m.unixTimestamp', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $all;
    }

    public function citesChunk(int $chatId, string $chunkId): bool
    {
        return $this->messages->chatCitesChunk($chatId, $chunkId);
    }

    public function count(int $chatId): int
    {
        return (int) $this->messages->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->where('m.chatId = :chatId')
            ->andWhere('m.status <> :hidden')
            ->setParameter('chatId', $chatId)
            ->setParameter('hidden', Message::STATUS_HIDDEN)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
