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

    public function remove(Partner $partner): void
    {
        $this->getEntityManager()->remove($partner);
        $this->getEntityManager()->flush();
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
