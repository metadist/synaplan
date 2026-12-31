<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Share;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Composite;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Share>
 */
class ShareRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private IamConfig $iamConfig,
    ) {
        parent::__construct($registry, Share::class);
    }

    public function save(Share $share, bool $flush = true): void
    {
        $this->getEntityManager()->persist($share);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Share $share, bool $flush = true): void
    {
        $this->getEntityManager()->remove($share);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Every share whose subject is this user, group, or everyone row.
     *
     * @return list<Share>
     */
    public function findBySubject(string $subjectType, int $subjectId): array
    {
        return $this->findBySubjectIds($subjectType, [$subjectId]);
    }

    /**
     * @param list<int> $subjectIds
     *
     * @return list<Share>
     */
    public function findBySubjectIds(string $subjectType, array $subjectIds): array
    {
        if ([] === $subjectIds) {
            return [];
        }

        /** @var list<Share> $rows */
        $rows = $this->createQueryBuilder('s')
            ->where('s.subjectType = :subjectType')
            ->andWhere('s.subjectId IN (:subjectIds)')
            ->setParameter('subjectType', $subjectType)
            ->setParameter('subjectIds', $subjectIds)
            ->orderBy('s.created', 'DESC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<Share>
     */
    public function findForResource(string $kind, string $resourceId): array
    {
        /** @var list<Share> $rows */
        $rows = $this->findBy(
            ['resourceKind' => $kind, 'resourceId' => $resourceId],
            ['created' => 'ASC'],
        );

        return $rows;
    }

    /**
     * @param list<string> $resourceIds
     *
     * @return list<Share>
     */
    public function findForResources(string $kind, array $resourceIds): array
    {
        if ([] === $resourceIds) {
            return [];
        }

        /** @var list<Share> $rows */
        $rows = $this->createQueryBuilder('s')
            ->where('s.resourceKind = :kind')
            ->andWhere('s.resourceId IN (:ids)')
            ->setParameter('kind', $kind)
            ->setParameter('ids', $resourceIds)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function findOneForSubject(
        string $kind,
        string $resourceId,
        string $subjectType,
        int $subjectId,
    ): ?Share {
        return $this->findOneBy([
            'resourceKind' => $kind,
            'resourceId' => $resourceId,
            'subjectType' => $subjectType,
            'subjectId' => $subjectId,
        ]);
    }

    /**
     * Shares that reach this user: themselves, any of their groups, or everyone.
     *
     * @param list<int> $groupIds
     *
     * @return list<Share>
     */
    public function findForSubjects(
        int $userId,
        array $groupIds,
        ?string $kind = null,
        ?string $resourceId = null,
    ): array {
        /** @var list<Share> $rows */
        $rows = $this->reaching($userId, $groupIds, $kind, $resourceId)->orderBy('s.created', 'ASC')->getQuery()->getResult();

        return $rows;
    }

    /**
     * @param list<int> $groupIds
     */
    private function reaching(int $userId, array $groupIds, ?string $kind, ?string $resourceId): QueryBuilder
    {
        $qb = $this->createQueryBuilder('s');
        $or = $qb->expr()->orX(
            $qb->expr()->andX(
                's.subjectType = :userType',
                's.subjectId = :userId',
            ),
            $this->everyoneSubjectExpression($qb),
        );
        $qb->setParameter('userType', Share::SUBJECT_USER)
            ->setParameter('userId', $userId)
            ->setParameter('everyoneType', Share::SUBJECT_EVERYONE);

        if ([] !== $groupIds) {
            $or->add($qb->expr()->andX(
                's.subjectType = :groupType',
                's.subjectId IN (:groupIds)',
            ));
            $qb->setParameter('groupType', Share::SUBJECT_GROUP)
                ->setParameter('groupIds', $groupIds);
        }

        $qb->where($or);
        if (null !== $kind && '' !== $kind) {
            $qb->andWhere('s.resourceKind = :kind')->setParameter('kind', $kind);
        }
        if (null !== $resourceId && '' !== $resourceId) {
            $qb->andWhere('s.resourceId = :resourceId')->setParameter('resourceId', $resourceId);
        }

        return $qb;
    }

    /**
     * DQL form of {@see IamConfig::everyoneShareReaches()}: everyone-shares
     * reach every account unless the operator turned that audience off. Then
     * only rows the platform wrote still match ({@see Share::PLATFORM_GRANTOR},
     * written by grantAsSystem and grantPlatformDistribution). A grant a person
     * wrote stays on the row and works again once the audience is back on (#2096).
     *
     * This is the one read seam for access: AccessGate, shared-with-me, RAG
     * scopes, shared prompts and tools all come through {@see reaching()}.
     */
    private function everyoneSubjectExpression(QueryBuilder $qb): Composite|string
    {
        if ($this->iamConfig->isEveryoneAudienceEnabled()) {
            return 's.subjectType = :everyoneType';
        }

        $qb->setParameter('platformGrantor', Share::PLATFORM_GRANTOR);

        return $qb->expr()->andX(
            's.subjectType = :everyoneType',
            's.grantedBy = :platformGrantor',
        );
    }

    /**
     * Highest permission this user holds on one resource, or null if none.
     *
     * It reads the column, not the share: an object this process has loaded
     * before keeps the level it had then, and an answer that takes minutes
     * asks again whether its person may still write.
     *
     * @param list<int> $groupIds
     */
    public function highestPermission(
        int $userId,
        array $groupIds,
        string $kind,
        string $resourceId,
    ): ?Permission {
        $highest = null;
        foreach ($this->reaching($userId, $groupIds, $kind, $resourceId)->select('s.permission')->getQuery()->getSingleColumnResult() as $level) {
            $permission = Permission::tryFrom((string) $level);
            if (null === $permission) {
                continue;
            }
            if (null === $highest || $permission->implies($highest)) {
                $highest = $permission;
            }
        }

        return $highest;
    }

    /**
     * Whether anybody at all holds this level or a higher one on the resource.
     * Reads the column, as {@see self::highestPermission()} does: a process
     * that runs for a while sees a level somebody changed in another request.
     */
    public function grantsAnyone(string $kind, string $resourceId, Permission $level): bool
    {
        $levels = $this->createQueryBuilder('s')
            ->select('DISTINCT s.permission')
            ->where('s.resourceKind = :kind')
            ->andWhere('s.resourceId = :resourceId')
            ->setParameter('kind', $kind)
            ->setParameter('resourceId', $resourceId)
            ->getQuery()
            ->getSingleColumnResult();
        foreach ($levels as $granted) {
            if (true === Permission::tryFrom((string) $granted)?->implies($level)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The resources of a kind this person holds at this level or a higher
     * one, by themselves or through a group. A row for everyone names nobody
     * and never counts.
     *
     * @param list<int> $groupIds
     *
     * @return list<string> resource ids
     */
    public function grantedByName(int $userId, array $groupIds, string $kind, Permission $level, ?string $resourceId = null): array
    {
        $query = $this->createQueryBuilder('s')
            ->select('DISTINCT s.resourceId AS id, s.permission AS level')
            ->where('s.resourceKind = :kind')
            ->andWhere('(s.subjectType = :person AND s.subjectId = :user) OR (s.subjectType = :group AND s.subjectId IN (:groups))')
            ->setParameter('kind', $kind)
            ->setParameter('person', Share::SUBJECT_USER)
            ->setParameter('user', $userId)
            ->setParameter('group', Share::SUBJECT_GROUP)
            // No group has the id 0; an empty list is no valid IN ().
            ->setParameter('groups', [] === $groupIds ? [0] : $groupIds);
        if (null !== $resourceId) {
            $query->andWhere('s.resourceId = :resource')->setParameter('resource', $resourceId);
        }
        /** @var list<array{id: string, level: string}> $rows */
        $rows = $query->getQuery()->getArrayResult();

        return array_values(array_unique(array_column(array_filter(
            $rows,
            static fn (array $row): bool => true === Permission::tryFrom($row['level'])?->implies($level),
        ), 'id')));
    }

    /**
     * Who holds a resource at this level or a higher one, read from the
     * columns: a process that runs for a while sees what another one changed.
     *
     * @return array{users: list<int>, groups: list<int>}
     */
    public function subjectsOf(string $kind, string $resourceId, Permission $level): array
    {
        /** @var list<array{type: string, id: int|string, level: string}> $rows */
        $rows = $this->createQueryBuilder('s')
            ->select('s.subjectType AS type, s.subjectId AS id, s.permission AS level')
            ->where('s.resourceKind = :kind')
            ->andWhere('s.resourceId = :resource')
            ->setParameter('kind', $kind)
            ->setParameter('resource', $resourceId)
            ->getQuery()
            ->getArrayResult();
        $subjects = ['users' => [], 'groups' => []];
        foreach ($rows as $row) {
            if (true !== Permission::tryFrom($row['level'])?->implies($level)) {
                continue;
            }
            match ($row['type']) {
                Share::SUBJECT_USER => $subjects['users'][] = (int) $row['id'],
                Share::SUBJECT_GROUP => $subjects['groups'][] = (int) $row['id'],
                default => null,
            };
        }

        return $subjects;
    }

    public function existsFor(string $kind, string $resourceId): bool
    {
        return $this->count(['resourceKind' => $kind, 'resourceId' => $resourceId]) > 0;
    }

    /**
     * Which of these resources are shared with anybody at all.
     *
     * @param list<string> $resourceIds
     *
     * @return list<string> resource ids
     */
    public function sharedAmong(string $kind, array $resourceIds): array
    {
        if ([] === $resourceIds) {
            return [];
        }

        return array_map(strval(...), $this->createQueryBuilder('s')
            ->select('DISTINCT s.resourceId')
            ->where('s.resourceKind = :kind')
            ->andWhere('s.resourceId IN (:ids)')
            ->setParameter('kind', $kind)
            ->setParameter('ids', $resourceIds)
            ->getQuery()
            ->getSingleColumnResult());
    }

    public function deleteByResource(string $kind, string $resourceId): void
    {
        $this->deleteByResources($kind, [$resourceId]);
    }

    /**
     * @param list<string> $resourceIds
     */
    public function deleteByResources(string $kind, array $resourceIds): void
    {
        if ([] === $resourceIds) {
            return;
        }
        $this->createQueryBuilder('s')
            ->delete()
            ->where('s.resourceKind = :kind')
            ->andWhere('s.resourceId IN (:resourceIds)')
            ->setParameter('kind', $kind)
            ->setParameter('resourceIds', $resourceIds)
            ->getQuery()
            ->execute();
    }

    /** Every share of the resource at one level gets another one. */
    public function lower(string $kind, string $resourceId, Permission $from, Permission $to): void
    {
        $this->createQueryBuilder('s')
            ->update()
            ->set('s.permission', ':to')
            ->where('s.resourceKind = :kind')
            ->andWhere('s.resourceId = :resourceId')
            ->andWhere('s.permission = :from')
            ->setParameter('kind', $kind)
            ->setParameter('resourceId', $resourceId)
            ->setParameter('from', $from->value)
            ->setParameter('to', $to->value)
            ->getQuery()
            ->execute();
    }

    public function deleteBySubjectUser(int $userId): void
    {
        $this->createQueryBuilder('s')
            ->delete()
            ->where('s.subjectType = :type')
            ->andWhere('s.subjectId = :userId')
            ->setParameter('type', Share::SUBJECT_USER)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute();
    }

    public function deleteBySubjectGroup(int $groupId): void
    {
        $this->createQueryBuilder('s')
            ->delete()
            ->where('s.subjectType = :type')
            ->andWhere('s.subjectId = :groupId')
            ->setParameter('type', Share::SUBJECT_GROUP)
            ->setParameter('groupId', $groupId)
            ->getQuery()
            ->execute();
    }

    public function deleteByGrantedBy(int $userId): void
    {
        $this->createQueryBuilder('s')
            ->delete()
            ->where('s.grantedBy = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute();
    }

    /**
     * Shares this user granted to one group. Grants made by anyone else are not included.
     *
     * @return list<Share>
     */
    public function findGrantedByUserToGroup(int $userId, int $groupId): array
    {
        /** @var list<Share> $rows */
        $rows = $this->createQueryBuilder('s')
            ->where('s.grantedBy = :userId')
            ->andWhere('s.subjectType = :type')
            ->andWhere('s.subjectId = :groupId')
            ->setParameter('userId', $userId)
            ->setParameter('type', Share::SUBJECT_GROUP)
            ->setParameter('groupId', $groupId)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function countGrantedByUserToGroup(int $userId, int $groupId): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->where('s.grantedBy = :userId')
            ->andWhere('s.subjectType = :type')
            ->andWhere('s.subjectId = :groupId')
            ->setParameter('userId', $userId)
            ->setParameter('type', Share::SUBJECT_GROUP)
            ->setParameter('groupId', $groupId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Remove shares on plugin-declared kinds for the given plugin_data ids.
     *
     * Plugin kind keys are always `{pluginId}:{name}`; no built-in kind carries
     * a colon. Matching on the key shape (not on loaded manifests) also cleans
     * rows left behind by a plugin that has since been uninstalled.
     *
     * @param list<int> $pluginDataIds
     */
    public function deleteByPluginDataIds(array $pluginDataIds): void
    {
        if ([] === $pluginDataIds) {
            return;
        }

        $this->createQueryBuilder('s')
            ->delete()
            ->where("s.resourceKind LIKE '%:%'")
            ->andWhere('s.resourceId IN (:ids)')
            ->setParameter('ids', array_map(static fn (int $id): string => (string) $id, $pluginDataIds))
            ->getQuery()
            ->execute();
    }

    public function deleteByOwnerKnowledgeFolders(int $ownerId): void
    {
        $prefix = $ownerId.':';
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix);

        $this->createQueryBuilder('s')
            ->delete()
            ->where('s.resourceKind = :kind')
            ->andWhere("s.resourceId LIKE :prefix ESCAPE '!'")
            ->setParameter('kind', 'knowledge_folder')
            ->setParameter('prefix', $escaped.'%')
            ->getQuery()
            ->execute();
    }
}
