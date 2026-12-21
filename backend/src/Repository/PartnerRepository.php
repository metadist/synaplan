<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Partner;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Partner>
 */
class PartnerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Partner::class);
    }

    public function save(Partner $partner): void
    {
        $this->getEntityManager()->persist($partner);
        $this->getEntityManager()->flush();
    }

    /**
     * Runs the statements of one change in one transaction: all of them
     * are written, or none is.
     *
     * @template T
     *
     * @param \Closure(): T $change
     *
     * @return T
     */
    public function atomically(\Closure $change): mixed
    {
        return $this->getEntityManager()->getConnection()->transactional($change);
    }

    /** Reads the row again, so the object says what the database says. */
    public function reload(Partner $partner): void
    {
        $this->getEntityManager()->refresh($partner);
    }

    /**
     * Writes the partner's fields at once, outside the unit of work, and
     * reads the row back. A sign-in keeps the registry in step this way: a
     * write that fails leaves the entity manager usable, which a failed
     * flush does not, and the partner object says what the row says.
     */
    public function write(Partner $partner): void
    {
        try {
            $this->getEntityManager()->getConnection()->executeStatement(
                'UPDATE BPARTNERS SET BNAME = :name, BSTATUS = :status, BDISTRIBUTORID = :distributorId, BAFFILIATEREF = :affiliateRef, BUPDATED = :updated WHERE BID = :id',
                [
                    'name' => $partner->getName(),
                    'status' => $partner->getStatus(),
                    'distributorId' => $partner->getDistributorId(),
                    'affiliateRef' => $partner->getAffiliateRef(),
                    'updated' => $partner->getUpdated(),
                    'id' => $partner->getId(),
                ],
            );
        } finally {
            $this->getEntityManager()->refresh($partner);
        }
    }

    /**
     * Removes the partner's row at once, so the caller's transaction
     * decides with it, and lets go of the object.
     */
    public function delete(Partner $partner): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM BPARTNERS WHERE BID = :id',
            ['id' => $partner->getId()],
        );
        $this->getEntityManager()->detach($partner);
    }

    /**
     * A new partner, or null when the slug or the affiliate reference is
     * taken: both are unique, so of two requests that add the same partner
     * at once, one adds it and the other learns that it exists.
     */
    public function insert(string $slug, string $name, string $status, ?string $affiliateRef, ?int $distributorId): ?Partner
    {
        $now = time();
        try {
            $this->getEntityManager()->getConnection()->executeStatement(
                'INSERT INTO BPARTNERS (BSLUG, BNAME, BSTATUS, BAFFILIATEREF, BDISTRIBUTORID, BCREATED, BUPDATED) VALUES (:slug, :name, :status, :affiliateRef, :distributorId, :now, :now)',
                ['slug' => $slug, 'name' => $name, 'status' => $status, 'affiliateRef' => $affiliateRef, 'distributorId' => $distributorId, 'now' => $now],
            );
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $this->findBySlug($slug);
    }

    public function findBySlug(string $slug): ?Partner
    {
        return $this->findOneBy(['slug' => $slug]);
    }

    /**
     * The partner of the slug, made when it is not there. Two requests that
     * make it at once both get the one row: the slug is unique.
     */
    public function findOrCreate(string $slug, string $name): Partner
    {
        $partner = $this->findBySlug($slug);
        if ($partner instanceof Partner) {
            return $partner;
        }

        $now = time();
        try {
            $this->getEntityManager()->getConnection()->executeStatement(
                'INSERT INTO BPARTNERS (BSLUG, BNAME, BSTATUS, BCREATED, BUPDATED) VALUES (:slug, :name, :status, :now, :now)',
                ['slug' => $slug, 'name' => $name, 'status' => Partner::STATUS_ACTIVE, 'now' => $now],
            );
        } catch (UniqueConstraintViolationException) {
            // Another request made it first.
        }

        $partner = $this->findBySlug($slug);
        if (!$partner instanceof Partner) {
            throw new \RuntimeException('A partner row was written but cannot be read back.');
        }

        return $partner;
    }

    /**
     * @return list<Partner>
     */
    public function ordered(): array
    {
        return $this->findBy([], ['name' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return list<Partner>
     */
    public function ofDistributor(int $userId): array
    {
        return $this->findBy(['distributorId' => $userId], ['name' => 'ASC', 'id' => 'ASC']);
    }

    public function hasDistributor(int $userId): bool
    {
        return false !== $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM BPARTNERS WHERE BDISTRIBUTORID = :userId LIMIT 1',
            ['userId' => $userId],
        );
    }

    /**
     * The partners of a distributor move under the operator.
     *
     * @return int how many partners moved
     */
    public function releaseDistributor(int $userId): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BPARTNERS SET BDISTRIBUTORID = NULL, BUPDATED = :now WHERE BDISTRIBUTORID = :userId',
            ['now' => time(), 'userId' => $userId],
        );
    }
}
