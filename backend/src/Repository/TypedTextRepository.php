<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;
use App\Entity\MessageMeta;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a person typed in a chat themselves.
 *
 * An incoming row says who the turn runs for, not who wrote its text: a mail
 * holds what was forwarded in it, a webhook and an MCP client pass on what
 * they like, and a mail or a page that starts a task becomes the message of
 * the task's owner ({@see MessageMeta::KEY_BROUGHT_TEXT}).
 */
final readonly class TypedTextRepository
{
    /** The web chat, the website widget, WhatsApp and Telegram. */
    private const TYPED_IN = ['WEB', 'WDGT', 'WTSP', 'TGRM'];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * @return list<string> newest first
     */
    public function latest(int $personId, int $chatId, int $limit): array
    {
        $brought = $this->em->createQueryBuilder()
            ->select('b.id')
            ->from(MessageMeta::class, 'b')
            ->where('b.message = m')
            ->andWhere('b.metaKey = :brought')
            ->getDQL();

        $rows = $this->em->createQueryBuilder()
            ->select('m.text')
            ->from(Message::class, 'm')
            ->where('m.chatId = :chatId')
            ->andWhere('m.direction = :direction')
            ->andWhere('COALESCE(m.authorId, m.userId) = :person')
            ->andWhere('m.messageType IN (:typedIn)')
            ->andWhere('NOT EXISTS ('.$brought.')')
            ->setParameter('chatId', $chatId)
            ->setParameter('direction', 'IN')
            ->setParameter('person', $personId)
            ->setParameter('typedIn', self::TYPED_IN)
            ->setParameter('brought', MessageMeta::KEY_BROUGHT_TEXT)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_map(strval(...), $rows));
    }
}
