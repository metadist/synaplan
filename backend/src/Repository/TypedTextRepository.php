<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;
use App\Entity\MessageMeta;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The messages of a chat in which a person typed a web address themselves
 * ({@see \App\Service\Message\TypedAddresses}).
 */
final readonly class TypedTextRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * @return list<string> newest first
     */
    public function latest(int $personId, int $chatId, int $limit): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('m.text')
            ->from(Message::class, 'm')
            ->innerJoin('m.metadata', 'typed', 'WITH', 'typed.metaKey = :typed')
            ->where('m.chatId = :chatId')
            ->andWhere('m.direction = :direction')
            ->andWhere('COALESCE(m.authorId, m.userId) = :person')
            ->setParameter('chatId', $chatId)
            ->setParameter('direction', 'IN')
            ->setParameter('person', $personId)
            ->setParameter('typed', MessageMeta::KEY_TYPED_ADDRESSES)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_map(strval(...), $rows));
    }
}
