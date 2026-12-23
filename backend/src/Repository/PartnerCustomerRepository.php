<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PartnerCustomer;
use App\Entity\User;
use App\Model\AccountOrigin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The link of an account to its partner. Every write is one statement, so
 * a link is never half written, and every read comes from the table: no
 * entity is kept that a later statement could leave stale. Nothing here
 * goes through the unit of work, so a write that fails leaves the entity
 * manager of the request usable.
 *
 * @extends ServiceEntityRepository<PartnerCustomer>
 */
class PartnerCustomerRepository extends ServiceEntityRepository
{
    /** Accounts that are closed are not a partner's customers in any number. */
    private const CLOSED_STATUSES = [User::ACCOUNT_STATUS_SUSPENDED, User::ACCOUNT_STATUS_BANNED];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PartnerCustomer::class);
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

    /**
     * Holds the partner's row until the transaction ends, and says what its
     * status is now. A link is written only to a partner that is still
     * there and still takes customers, and a partner is changed or removed
     * only while no link to it is being written: whoever comes second waits
     * and then sees what the first one did.
     *
     * @return string|null the status the row has now; null when the partner is gone
     */
    public function holdPartner(int $partnerId): ?string
    {
        $status = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT BSTATUS FROM BPARTNERS WHERE BID = :partnerId FOR UPDATE',
            ['partnerId' => $partnerId],
        );

        return false === $status ? null : (string) $status;
    }

    /**
     * @return array{partnerId: int, via: string, role: string, roleVia: string|null, created: int}|null
     */
    public function of(int $userId): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT BPARTNERID, BVIA, BROLE, BROLEVIA, BCREATED FROM BPARTNERCUSTOMERS WHERE BUSERID = :userId',
            ['userId' => $userId],
        );
        if (false === $row) {
            return null;
        }

        return [
            'partnerId' => (int) $row['BPARTNERID'],
            'via' => (string) $row['BVIA'],
            'role' => (string) $row['BROLE'],
            'roleVia' => null === $row['BROLEVIA'] ? null : (string) $row['BROLEVIA'],
            'created' => (int) $row['BCREATED'],
        ];
    }

    /**
     * Links the account when it has no partner yet. The account is the
     * primary key, so of two doors that race, one writes and the other
     * learns that the account is taken. The row is written from the
     * account's own row: an account that was erased since the caller
     * loaded it gets no link.
     *
     * @return bool|null true when this call wrote the link; false when the account already has a partner; null when the account is gone
     */
    public function insertIfAbsent(int $userId, int $partnerId, string $via, string $role = PartnerCustomer::ROLE_CUSTOMER, ?string $roleVia = null): ?bool
    {
        try {
            $written = (int) $this->getEntityManager()->getConnection()->executeStatement(
                'INSERT INTO BPARTNERCUSTOMERS (BUSERID, BPARTNERID, BVIA, BROLE, BROLEVIA, BCREATED)
                 SELECT u.BID, :partnerId, :via, :role, :roleVia, :now FROM BUSER u WHERE u.BID = :userId',
                ['userId' => $userId, 'partnerId' => $partnerId, 'via' => $via, 'role' => $role, 'roleVia' => $roleVia, 'now' => time()],
                ['userId' => ParameterType::INTEGER, 'partnerId' => ParameterType::INTEGER, 'now' => ParameterType::INTEGER],
            );
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return 1 === $written ? true : null;
    }

    /**
     * Changes the role of a link that is still what the caller read: the
     * same partner, role and source. A link that another request changed
     * in between is left alone, so one source never overwrites what
     * another source gave meanwhile.
     *
     * @param array{partnerId: int, role: string, roleVia: string|null} $read the link as the caller read it
     *
     * @return bool true when this call changed the role
     */
    public function setRole(int $userId, array $read, string $role, ?string $roleVia): bool
    {
        return 1 === (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BPARTNERCUSTOMERS SET BROLE = :role, BROLEVIA = :roleVia
             WHERE BUSERID = :userId AND BPARTNERID = :partnerId AND BROLE = :wasRole AND BROLEVIA <=> :wasRoleVia',
            [
                'role' => $role,
                'roleVia' => $roleVia,
                'userId' => $userId,
                'partnerId' => $read['partnerId'],
                'wasRole' => $read['role'],
                'wasRoleVia' => $read['roleVia'],
            ],
        );
    }

    /**
     * An administrator moves the account: it arrives as a plain customer.
     * Only the link the caller read is moved. A link that another request
     * moved or removed in between is left alone.
     *
     * @param array{partnerId: int, via: string} $read the link as the caller read it
     *
     * @return bool true when this call moved the link
     */
    public function move(int $userId, array $read, int $partnerId): bool
    {
        return 1 === (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BPARTNERCUSTOMERS SET BPARTNERID = :partnerId, BVIA = :via, BROLE = :role, BROLEVIA = NULL
             WHERE BUSERID = :userId AND BPARTNERID = :wasPartnerId AND BVIA = :wasVia',
            [
                'partnerId' => $partnerId,
                'via' => PartnerCustomer::VIA_ADMIN,
                'role' => PartnerCustomer::ROLE_CUSTOMER,
                'userId' => $userId,
                'wasPartnerId' => $read['partnerId'],
                'wasVia' => $read['via'],
            ],
        );
    }

    /**
     * Removes the link the caller read, and no other: an account that
     * another request moved in between keeps its new partner.
     *
     * @param array{partnerId: int, via: string} $read the link as the caller read it
     *
     * @return bool true when this call removed the link
     */
    public function deleteOf(int $userId, array $read): bool
    {
        return 1 === (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM BPARTNERCUSTOMERS WHERE BUSERID = :userId AND BPARTNERID = :wasPartnerId AND BVIA = :wasVia',
            ['userId' => $userId, 'wasPartnerId' => $read['partnerId'], 'wasVia' => $read['via']],
        );
    }

    /** Removes whatever link the account has: an erased account keeps none. */
    public function delete(int $userId): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM BPARTNERCUSTOMERS WHERE BUSERID = :userId',
            ['userId' => $userId],
        );
    }

    /**
     * How many accounts are the partner's customers, closed ones included.
     * A link whose account is gone is not one of them.
     */
    public function countOf(int $partnerId): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM BPARTNERCUSTOMERS c INNER JOIN BUSER u ON u.BID = c.BUSERID WHERE c.BPARTNERID = :partnerId',
            ['partnerId' => $partnerId],
        );
    }

    /**
     * Removes every link to the partner. For the moment a partner without
     * a customer is removed: what is left then are links whose account was
     * erased in the same moment they were written.
     */
    public function deleteOfPartner(int $partnerId): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM BPARTNERCUSTOMERS WHERE BPARTNERID = :partnerId',
            ['partnerId' => $partnerId],
        );
    }

    /**
     * The numbers of each partner, over accounts that are not closed: one
     * grouped query, no account in the answer.
     *
     * @param list<int> $partnerIds
     *
     * @return array<int, array{customers: int, activeCustomers: int, managers: int, doors: array<string, int>}>
     */
    public function numbers(array $partnerIds, int $activeSince): array
    {
        if ([] === $partnerIds) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT c.BPARTNERID AS partner, c.BVIA AS via, COUNT(*) AS customers,
                    SUM(CASE WHEN u.BLASTACTIVE >= :since THEN 1 ELSE 0 END) AS active,
                    SUM(CASE WHEN c.BROLE = :manager THEN 1 ELSE 0 END) AS managers
             FROM BPARTNERCUSTOMERS c
             INNER JOIN BUSER u ON u.BID = c.BUSERID
             WHERE c.BPARTNERID IN (:partners) AND u.BACCOUNTSTATUS NOT IN (:closed)
             GROUP BY c.BPARTNERID, c.BVIA',
            ['partners' => $partnerIds, 'since' => $activeSince, 'manager' => PartnerCustomer::ROLE_MANAGER, 'closed' => self::CLOSED_STATUSES],
            ['partners' => ArrayParameterType::INTEGER, 'closed' => ArrayParameterType::STRING],
        );

        $numbers = [];
        foreach ($rows as $row) {
            $partner = (int) $row['partner'];
            $numbers[$partner] ??= ['customers' => 0, 'activeCustomers' => 0, 'managers' => 0, 'doors' => []];
            $numbers[$partner]['customers'] += (int) $row['customers'];
            $numbers[$partner]['activeCustomers'] += (int) $row['active'];
            $numbers[$partner]['managers'] += (int) $row['managers'];
            $numbers[$partner]['doors'][(string) $row['via']] = (int) $row['customers'];
        }

        return $numbers;
    }

    /**
     * The accounts of one partner, for the people who may see them.
     *
     * @return list<array{id: int, email: string, status: string, created: string, lastActive: int, details: string, via: string, role: string, roleVia: string|null, linked: int}>
     */
    public function people(int $partnerId, int $limit, int $offset): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT u.BID AS id, u.BMAIL AS email, u.BACCOUNTSTATUS AS status, u.BCREATED AS created, u.BLASTACTIVE AS lastActive,
                    u.BUSERDETAILS AS details, c.BVIA AS via, c.BROLE AS role, c.BROLEVIA AS roleVia, c.BCREATED AS linked
             FROM BPARTNERCUSTOMERS c
             INNER JOIN BUSER u ON u.BID = c.BUSERID
             WHERE c.BPARTNERID = :partnerId
             ORDER BY u.BMAIL ASC, u.BID ASC
             LIMIT '.max(1, $limit).' OFFSET '.max(0, $offset),
            ['partnerId' => $partnerId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'status' => (string) $row['status'],
            'created' => (string) $row['created'],
            'lastActive' => (int) $row['lastActive'],
            'details' => (string) $row['details'],
            'via' => (string) $row['via'],
            'role' => (string) $row['role'],
            'roleVia' => null === $row['roleVia'] ? null : (string) $row['roleVia'],
            'linked' => (int) $row['linked'],
        ], $rows);
    }

    /**
     * Accounts a partner's sign-in made that have no link yet (made before
     * the registry existed).
     *
     * @return list<int>
     */
    public function unlinkedSignInAccounts(string $slug): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT u.BID FROM BUSER u
             LEFT JOIN BPARTNERCUSTOMERS c ON c.BUSERID = u.BID
             WHERE u.BORIGIN = :origin AND u.BORIGINREF = :slug AND c.BUSERID IS NULL',
            ['origin' => AccountOrigin::Partner->value, 'slug' => $slug],
        );

        return array_map('intval', $ids);
    }

    /**
     * Every manager a given source made, in one query.
     *
     * @return array<int, list<int>> account ids by partner id
     */
    public function managersBySource(string $roleVia): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT BPARTNERID AS partner, BUSERID AS user FROM BPARTNERCUSTOMERS WHERE BROLE = :role AND BROLEVIA = :roleVia ORDER BY BPARTNERID ASC, BUSERID ASC',
            ['role' => PartnerCustomer::ROLE_MANAGER, 'roleVia' => $roleVia],
        );
        $managers = [];
        foreach ($rows as $row) {
            $managers[(int) $row['partner']][] = (int) $row['user'];
        }

        return $managers;
    }

    /**
     * @return list<int> the partner's managers a given source made
     */
    public function managerIds(int $partnerId, string $roleVia): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT BUSERID FROM BPARTNERCUSTOMERS WHERE BPARTNERID = :partnerId AND BROLE = :role AND BROLEVIA = :roleVia',
            ['partnerId' => $partnerId, 'role' => PartnerCustomer::ROLE_MANAGER, 'roleVia' => $roleVia],
        );

        return array_map('intval', $ids);
    }
}
