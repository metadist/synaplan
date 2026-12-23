<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\GuestSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GuestSession>
 */
class GuestSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GuestSession::class);
    }

    public function save(GuestSession $session, bool $flush = false): void
    {
        $this->getEntityManager()->persist($session);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function findBySessionId(string $sessionId): ?GuestSession
    {
        return $this->findOneBy(['sessionId' => $sessionId]);
    }

    /**
     * The session, locked for the rest of the caller's transaction.
     */
    public function findBySessionIdForUpdate(string $sessionId): ?GuestSession
    {
        return $this->createQueryBuilder('gs')
            ->where('gs.sessionId = :sessionId')
            ->setParameter('sessionId', $sessionId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();
    }

    public function countActiveSessionsByIp(string $ip): int
    {
        return (int) $this->createQueryBuilder('gs')
            ->select('COUNT(gs.id)')
            ->where('gs.ipAddress = :ip')
            ->andWhere('gs.expires > :now')
            ->setParameter('ip', $ip)
            ->setParameter('now', time())
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Sum the message counts across all active (non-expired) guest sessions
     * originating from the given IP address.
     *
     * Used to enforce a per-IP message budget so that closing/reopening
     * incognito windows cannot reset the guest trial quota.
     */
    public function sumActiveMessageCountByIp(string $ip, ?int $excludeSessionId = null): int
    {
        $qb = $this->createQueryBuilder('gs')
            ->select('COALESCE(SUM(gs.messageCount), 0)')
            ->where('gs.ipAddress = :ip')
            ->andWhere('gs.expires > :now')
            ->setParameter('ip', $ip)
            ->setParameter('now', time());

        if (null !== $excludeSessionId) {
            $qb->andWhere('gs.id != :excludeId')
                ->setParameter('excludeId', $excludeSessionId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Counts one more message of the session, unless it has none left. The
     * check and the count are one statement, so turns that start at the same
     * time cannot spend past the limit, and none of their counts is lost.
     *
     * @return bool false when no message was left
     */
    public function spendMessage(int $id): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BGUEST_SESSIONS SET BMESSAGECOUNT = BMESSAGECOUNT + 1 WHERE BID = :id AND BMESSAGECOUNT < BMAXMESSAGES'
        );
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Gives back a message {@see spendMessage()} counted, for a turn that was
     * refused after it. One statement, so no count of another turn is lost.
     */
    public function returnMessage(int $id): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BGUEST_SESSIONS SET BMESSAGECOUNT = BMESSAGECOUNT - 1 WHERE BID = :id AND BMESSAGECOUNT > 0'
        );
        $statement->bindValue('id', $id, ParameterType::INTEGER);
        $statement->executeStatement();
    }

    public function deleteExpiredSessions(): int
    {
        return $this->createQueryBuilder('gs')
            ->delete()
            ->where('gs.expires < :now')
            ->setParameter('now', time())
            ->getQuery()
            ->execute();
    }
}
