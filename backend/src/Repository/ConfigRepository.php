<?php

namespace App\Repository;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

class ConfigRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ?ConfigEnvOverride $envOverride = null,
    ) {
        parent::__construct($registry, Config::class);
    }

    /**
     * Get configuration value.
     *
     * A CONFIG_<GROUP>_<SETTING> environment pin ({@see ConfigEnvOverride})
     * wins over every row, per-user rows included.
     */
    public function getValue(int $ownerId, string $group, string $setting): ?string
    {
        $pinned = $this->pinned($group, $setting);
        if (null !== $pinned) {
            return $pinned;
        }

        $config = $this->findOneBy([
            'ownerId' => $ownerId,
            'group' => $group,
            'setting' => $setting,
        ]);

        return $config?->getValue();
    }

    /**
     * The CONFIG_* pin for this setting, or null when the environment does not pin it.
     */
    public function pinned(string $group, string $setting): ?string
    {
        return $this->envOverride?->forced($group, $setting);
    }

    /**
     * Get all configs for a group and owner (with fallback to owner=0).
     */
    public function getByGroup(int $ownerId, string $group): array
    {
        return $this->createQueryBuilder('c')
            ->where('c.group = :group')
            ->andWhere('c.ownerId IN (:ownerIds)')
            ->setParameter('group', $group)
            ->setParameter('ownerIds', [0, $ownerId])
            ->orderBy('c.ownerId', 'DESC') // User-specific configs override defaults
            ->getQuery()
            ->getResult();
    }

    /**
     * Set configuration value (upsert).
     */
    /**
     * Insert the row only when this owner, group and setting are still empty.
     * The stored value is returned, which may belong to a writer that won the race.
     */
    public function insertIfAbsent(int $ownerId, string $group, string $setting, string $value): ?string
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT IGNORE INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE, BLOCKED) VALUES (?, ?, ?, ?, 0)',
            [$ownerId, $group, $setting, $value],
        );

        return $this->getValue($ownerId, $group, $setting);
    }

    /**
     * Replace the value only while it is still the one the caller read. The
     * stored value is returned, which belongs to another writer when that one
     * was faster.
     */
    public function replaceIfUnchanged(int $ownerId, string $group, string $setting, string $expected, string $value): ?string
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BCONFIG SET BVALUE = :value
             WHERE BOWNERID = :owner AND BGROUP = :group AND BSETTING = :setting AND BVALUE = :expected',
        );
        $statement->bindValue('value', $value);
        $statement->bindValue('owner', $ownerId);
        $statement->bindValue('group', $group);
        $statement->bindValue('setting', $setting);
        $statement->bindValue('expected', $expected);
        $statement->executeStatement();

        $config = $this->findByOwnerGroupAndSetting($ownerId, $group, $setting);
        if (null === $config) {
            return null;
        }
        // The row may already be loaded with the value from before the update.
        $this->getEntityManager()->refresh($config);

        return $config->getValue();
    }

    /**
     * Writes one row in a single statement, so two requests that set the same
     * setting at once both succeed and the later value stays.
     */
    public function upsertValue(int $ownerId, string $group, string $setting, string $value): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE, BLOCKED) VALUES (:owner, :group, :setting, :value, 0)
             ON DUPLICATE KEY UPDATE BVALUE = VALUES(BVALUE)',
        );
        $statement->bindValue('owner', $ownerId);
        $statement->bindValue('group', $group);
        $statement->bindValue('setting', $setting);
        $statement->bindValue('value', $value);
        $statement->executeStatement();
    }

    /**
     * The rows one owner has in a group, read from the database as they are
     * now (no instance fallback, no entity cache).
     *
     * @return array<string, string> setting => value
     */
    public function ownValues(int $ownerId, string $group): array
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT BSETTING, BVALUE FROM BCONFIG WHERE BOWNERID = :owner AND BGROUP = :group',
        );
        $statement->bindValue('owner', $ownerId);
        $statement->bindValue('group', $group);

        $values = [];
        foreach ($statement->executeQuery()->fetchAllAssociative() as $row) {
            $values[(string) $row['BSETTING']] = (string) $row['BVALUE'];
        }

        return $values;
    }

    public function setValue(int $ownerId, string $group, string $setting, string $value): Config
    {
        $config = $this->findOneBy([
            'ownerId' => $ownerId,
            'group' => $group,
            'setting' => $setting,
        ]);

        if (!$config) {
            $config = new Config();
            $config->setOwnerId($ownerId);
            $config->setGroup($group);
            $config->setSetting($setting);
        }

        $config->setValue($value);
        $this->getEntityManager()->persist($config);
        $this->getEntityManager()->flush();

        return $config;
    }

    /**
     * Delete a configuration row if it exists (no-op when absent).
     *
     * Returns true when a row was removed. Used to drop a per-user override so
     * the owner falls back to the global/default value again.
     */
    public function deleteValue(int $ownerId, string $group, string $setting): bool
    {
        $config = $this->findOneBy([
            'ownerId' => $ownerId,
            'group' => $group,
            'setting' => $setting,
        ]);

        if (!$config) {
            return false;
        }

        $this->getEntityManager()->remove($config);
        $this->getEntityManager()->flush();

        return true;
    }

    /**
     * Values of one setting for many owners. Owners with no row are omitted.
     *
     * @param list<int> $ownerIds
     *
     * @return array<int, string> ownerId => value
     */
    public function getValuesForOwners(array $ownerIds, string $group, string $setting): array
    {
        $ownerIds = array_values(array_unique(array_map(intval(...), $ownerIds)));
        if ([] === $ownerIds) {
            return [];
        }

        $values = [];
        foreach (array_chunk($ownerIds, 1000) as $chunk) {
            $rows = $this->createQueryBuilder('c')
                ->select('c.ownerId AS ownerId', 'c.value AS value')
                ->where('c.group = :group')
                ->andWhere('c.setting = :setting')
                ->andWhere('c.ownerId IN (:ownerIds)')
                ->setParameter('group', $group)
                ->setParameter('setting', $setting)
                ->setParameter('ownerIds', $chunk, ArrayParameterType::INTEGER)
                ->getQuery()
                ->getArrayResult();

            foreach ($rows as $row) {
                $values[(int) $row['ownerId']] = (string) $row['value'];
            }
        }

        return $values;
    }

    /**
     * Find config by owner, group and setting.
     */
    public function findByOwnerGroupAndSetting(int $ownerId, string $group, string $setting): ?Config
    {
        return $this->findOneBy([
            'ownerId' => $ownerId,
            'group' => $group,
            'setting' => $setting,
        ]);
    }

    /**
     * Save config.
     */
    public function save(Config $config, bool $flush = true): void
    {
        $this->getEntityManager()->persist($config);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Remove config.
     */
    public function remove(Config $config, bool $flush = true): void
    {
        $this->getEntityManager()->remove($config);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Remove multiple configs in a single flush.
     *
     * @param Config[] $configs
     */
    public function removeAll(array $configs): void
    {
        $em = $this->getEntityManager();
        foreach ($configs as $config) {
            $em->remove($config);
        }
        $em->flush();
    }
}
