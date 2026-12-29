<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProjectMemberFeed;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Written with single statements, so two clicks at once leave one row and
 * the answer is always the address that is stored.
 *
 * @extends ServiceEntityRepository<ProjectMemberFeed>
 */
final class ProjectMemberFeedRepository extends ServiceEntityRepository
{
    private const TIME = 'Y-m-d H:i:s';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProjectMemberFeed::class);
    }

    /** As it is stored now, not as this request read it before. */
    public function findOf(int $projectId, int $userId): ?ProjectMemberFeed
    {
        $feed = $this->createQueryBuilder('f')
            ->where('f.projectId = :project')
            ->andWhere('f.userId = :user')
            ->setParameter('project', $projectId)
            ->setParameter('user', $userId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $feed instanceof ProjectMemberFeed ? $feed : null;
    }

    public function findByHash(string $hash): ?ProjectMemberFeed
    {
        return $this->findOneBy(['tokenHash' => $hash]);
    }

    /**
     * Stores an address.
     *
     * @param bool        $replace whether it takes the place of the one the person has; else that one stays
     * @param string|null $zone    null keeps the zone that is stored
     *
     * @return bool whether it was stored; false when the person's own address stayed
     */
    public function put(int $projectId, int $userId, string $hash, string $sealed, ?string $zone, \DateTimeImmutable $at, bool $replace): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'INSERT INTO BPROJECTMEMBERFEEDS (BPROJECTID, BUSERID, BTOKEN, BTOKENSEALED, BTIMEZONE, BCREATED)
             VALUES (:project, :user, :hash, :sealed, :zone, :at) ON DUPLICATE KEY UPDATE '
            .($replace
                ? 'BTOKEN = VALUES(BTOKEN), BTOKENSEALED = VALUES(BTOKENSEALED), BTIMEZONE = COALESCE(VALUES(BTIMEZONE), BTIMEZONE), BCREATED = VALUES(BCREATED), BLASTREADAT = NULL'
                : 'BID = BID')
        );
        $statement->bindValue('project', $projectId, ParameterType::INTEGER);
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('hash', $hash);
        $statement->bindValue('sealed', $sealed);
        $statement->bindValue('zone', $zone);
        $statement->bindValue('at', self::time($at));

        return $statement->executeStatement() > 0;
    }

    /** Only while the address is still the one that was read. */
    public function markRead(ProjectMemberFeed $feed, \DateTimeImmutable $at): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('UPDATE BPROJECTMEMBERFEEDS SET BLASTREADAT = :at WHERE BID = :id AND BTOKEN = :hash');
        $statement->bindValue('at', self::time($at));
        $statement->bindValue('id', $feed->getId(), ParameterType::INTEGER);
        $statement->bindValue('hash', $feed->getTokenHash());
        $statement->executeStatement();
    }

    public function remove(int $projectId, int $userId): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('DELETE FROM BPROJECTMEMBERFEEDS WHERE BPROJECTID = :project AND BUSERID = :user');
        $statement->bindValue('project', $projectId, ParameterType::INTEGER);
        $statement->bindValue('user', $userId, ParameterType::INTEGER);

        return $statement->executeStatement() > 0;
    }

    public function deleteByProject(int $projectId): void
    {
        $this->deleteBy('BPROJECTID', $projectId);
    }

    public function deleteByUser(int $userId): void
    {
        $this->deleteBy('BUSERID', $userId);
    }

    private function deleteBy(string $column, int $id): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('DELETE FROM BPROJECTMEMBERFEEDS WHERE '.$column.' = :id');
        $statement->bindValue('id', $id, ParameterType::INTEGER);
        $statement->executeStatement();
    }

    private static function time(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
