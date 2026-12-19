<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AuditLogEntry;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AuditLogEntry>
 */
class AuditLogEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLogEntry::class);
    }

    public function save(AuditLogEntry $entry, bool $flush = true): void
    {
        $this->getEntityManager()->persist($entry);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Writes one row at once, in the caller's database transaction and
     * outside the unit of work. A change written the same way commits or
     * rolls back together with its row, and a failure leaves the entity
     * manager usable, which a failed flush does not.
     *
     * @param array<string, mixed>|null $subject
     */
    public function append(int $actorId, string $action, string $resourceKind, string $resourceId, ?array $subject, string $ip): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO BAUDITLOG (BACTORID, BACTION, BRESOURCEKIND, BRESOURCEID, BSUBJECT, BIP, BCREATED) VALUES (:actorId, :action, :kind, :resourceId, :subject, :ip, :now)',
            [
                'actorId' => $actorId,
                'action' => $action,
                'kind' => $resourceKind,
                'resourceId' => $resourceId,
                'subject' => null === $subject ? null : json_encode($subject, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'ip' => $ip,
                'now' => time(),
            ],
        );
    }

    /**
     * Newest first. `$afterId` is a cursor (exclusive) for the next page.
     *
     * @return list<AuditLogEntry>
     */
    public function listFiltered(
        ?int $actorId,
        ?string $action,
        ?string $kind,
        ?int $from,
        ?int $to,
        ?int $afterId,
        int $limit,
    ): array {
        $qb = $this->createQueryBuilder('a')->orderBy('a.id', 'DESC')->setMaxResults($limit);
        if (null !== $actorId) {
            $qb->andWhere('a.actorId = :actor')->setParameter('actor', $actorId);
        }
        if (null !== $action && '' !== $action) {
            $qb->andWhere('a.action = :action')->setParameter('action', $action);
        }
        if (null !== $kind && '' !== $kind) {
            $qb->andWhere('a.resourceKind = :kind')->setParameter('kind', $kind);
        }
        if (null !== $from) {
            $qb->andWhere('a.created >= :from')->setParameter('from', $from);
        }
        if (null !== $to) {
            $qb->andWhere('a.created <= :to')->setParameter('to', $to);
        }
        if (null !== $afterId) {
            $qb->andWhere('a.id < :after')->setParameter('after', $afterId);
        }

        /** @var list<AuditLogEntry> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    public function deleteOlderThan(int $createdBefore, int $batchSize = 5000): int
    {
        if ($createdBefore <= 0 || $batchSize < 1) {
            return 0;
        }

        $conn = $this->getEntityManager()->getConnection();
        $deleted = 0;
        do {
            $ids = $conn->fetchFirstColumn(
                'SELECT BID FROM BAUDITLOG WHERE BCREATED < :before ORDER BY BID ASC LIMIT '.$batchSize,
                ['before' => $createdBefore],
            );
            if ([] === $ids) {
                break;
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $deleted += $conn->executeStatement(
                'DELETE FROM BAUDITLOG WHERE BID IN ('.$placeholders.')',
                array_map(static fn (mixed $id): int => (int) $id, $ids),
            );
        } while (count($ids) === $batchSize);

        return $deleted;
    }

    /**
     * The level an administrator set after a subscription started. The newest
     * such change wins, including when it equals the Stripe tier.
     */
    public function levelSetAfter(int $userId, int $after): ?string
    {
        $level = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT JSON_UNQUOTE(JSON_EXTRACT(BSUBJECT, \'$.new_level\'))
             FROM BAUDITLOG
             WHERE BACTION = :action
               AND BRESOURCEKIND = :kind
               AND BRESOURCEID = :id
               AND BCREATED > :after
             ORDER BY BCREATED DESC
             LIMIT 1',
            [
                'action' => 'admin.user_level_change',
                'kind' => 'user',
                'id' => (string) $userId,
                'after' => $after,
            ],
        );
        if (!is_string($level) || '' === $level) {
            return null;
        }

        return strtoupper($level);
    }
}
