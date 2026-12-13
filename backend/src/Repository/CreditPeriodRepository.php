<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CreditPeriod;
use App\Model\CreditPeriodTotals;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Statement;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The billing months in BUSER_CREDIT_PERIODS: one row per account and month.
 *
 * A row is open while BCREDIT_USED is NULL and closed once it is filled.
 * Every write is one plain SQL statement, so the database decides between
 * two requests: the key of account and month start lets one of them write
 * the row, and `BCREDIT_USED IS NULL` lets one of them close it.
 *
 * On a database cluster the request that loses can be told "deadlock" in
 * place of "duplicate key". That is the same lost write, and each write here
 * answers it with false. Inside a transaction the database has rolled
 * everything back by then, so there the error is passed on.
 *
 * Used by {@see \App\Service\Billing\CreditLedger}, and by the account
 * erasure.
 *
 * @extends ServiceEntityRepository<CreditPeriod>
 */
class CreditPeriodRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CreditPeriod::class);
    }

    /**
     * The credit all closed months of the account used, and the end of the
     * latest closed month. An open month counts for neither.
     */
    public function totalsFor(int $userId): CreditPeriodTotals
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT COALESCE(SUM(BCREDIT_USED), 0) AS credit_used,
                    MAX(CASE WHEN BCREDIT_USED IS NOT NULL THEN BPERIOD_END END) AS last_end
               FROM BUSER_CREDIT_PERIODS
              WHERE BUSERID = :user'
        );
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $row = $statement->executeQuery()->fetchAssociative() ?: [];

        return new CreditPeriodTotals(
            (string) ($row['credit_used'] ?? '0.000000'),
            isset($row['last_end']) ? (int) $row['last_end'] : null,
        );
    }

    /**
     * The first open month of the account that starts at $from or later:
     * its start, the end stored with it, and the included budget it holds in
     * euros with two decimals. Null when there is none.
     *
     * @return array{start: int, end: int, included: string}|null
     */
    public function openMonthFrom(int $userId, int $from): ?array
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT BPERIOD_START, BPERIOD_END, BINCLUDED FROM BUSER_CREDIT_PERIODS
              WHERE BUSERID = :user AND BPERIOD_START >= :from AND BCREDIT_USED IS NULL
              ORDER BY BPERIOD_START
              LIMIT 1'
        );
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('from', $from, ParameterType::INTEGER);
        $row = $statement->executeQuery()->fetchAssociative();
        if (false === $row) {
            return null;
        }

        return [
            'start' => (int) $row['BPERIOD_START'],
            'end' => (int) $row['BPERIOD_END'],
            'included' => (string) $row['BINCLUDED'],
        ];
    }

    /**
     * Writes the open row of a month. False when the month already has a row.
     *
     * @param string $included the plan's included budget in euros, two decimals
     */
    public function open(int $userId, int $periodStart, int $periodEnd, string $included, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'INSERT INTO BUSER_CREDIT_PERIODS (BUSERID, BPERIOD_START, BPERIOD_END, BINCLUDED, BCREATED)
             VALUES (:user, :start, :end, :included, :created)'
        );
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('start', $periodStart, ParameterType::INTEGER);
        $statement->bindValue('end', $periodEnd, ParameterType::INTEGER);
        $statement->bindValue('included', $included);
        $statement->bindValue('created', $at, ParameterType::INTEGER);

        return 1 === $this->written($statement);
    }

    /**
     * Sets the included budget of a month that is still open. A closed
     * month keeps the figure it was closed with.
     *
     * @param string $included the plan's included budget in euros, two decimals
     */
    public function follow(int $userId, int $periodStart, string $included): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BUSER_CREDIT_PERIODS SET BINCLUDED = :included
              WHERE BUSERID = :user AND BPERIOD_START = :start AND BCREDIT_USED IS NULL'
        );
        $statement->bindValue('included', $included);
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('start', $periodStart, ParameterType::INTEGER);
        $this->written($statement);
    }

    /**
     * Closes the open row of a month that has ended: fills in what was
     * charged and the credit that used. The month keeps the end it was
     * written with. True when this call closed it. False when another
     * request closed it first; its figures stand.
     *
     * @param string $charged    the charged usage of the month in euros, six decimals
     * @param string $creditUsed the credit the month used in euros, six decimals
     */
    public function close(int $userId, int $periodStart, string $charged, string $creditUsed): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BUSER_CREDIT_PERIODS SET BCHARGED = :charged, BCREDIT_USED = :credit_used
              WHERE BUSERID = :user AND BPERIOD_START = :start AND BCREDIT_USED IS NULL'
        );
        $statement->bindValue('charged', $charged);
        $statement->bindValue('credit_used', $creditUsed);
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('start', $periodStart, ParameterType::INTEGER);

        return 1 === $this->written($statement);
    }

    /**
     * Writes the closed row of an ended month that has no row yet, because
     * the budget was not read while it ran. False when the month has a row
     * by now.
     *
     * @param string $included   the included budget the month is closed with, in euros, two decimals
     * @param string $charged    the charged usage of the month in euros, six decimals
     * @param string $creditUsed the credit the month used in euros, six decimals
     */
    public function addClosed(int $userId, int $periodStart, int $periodEnd, string $included, string $charged, string $creditUsed, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'INSERT INTO BUSER_CREDIT_PERIODS (BUSERID, BPERIOD_START, BPERIOD_END, BINCLUDED, BCHARGED, BCREDIT_USED, BCREATED)
             VALUES (:user, :start, :end, :included, :charged, :credit_used, :created)'
        );
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('start', $periodStart, ParameterType::INTEGER);
        $statement->bindValue('end', $periodEnd, ParameterType::INTEGER);
        $statement->bindValue('included', $included);
        $statement->bindValue('charged', $charged);
        $statement->bindValue('credit_used', $creditUsed);
        $statement->bindValue('created', $at, ParameterType::INTEGER);

        return 1 === $this->written($statement);
    }

    /** Removes every month of the account. Called when the account is erased. */
    public function deleteForUser(int $userId): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('DELETE FROM BUSER_CREDIT_PERIODS WHERE BUSERID = :user');
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->executeStatement();
    }

    /**
     * Runs one write and returns the rows it changed. A write that lost
     * against another request changed none: the row it wanted to add is
     * there, or a cluster node refused it.
     */
    private function written(Statement $statement): int
    {
        try {
            return (int) $statement->executeStatement();
        } catch (UniqueConstraintViolationException) {
            return 0;
        } catch (RetryableException $lost) {
            // Inside a transaction the database has rolled everything back:
            // the caller of that transaction has to know.
            if ($this->getEntityManager()->getConnection()->isTransactionActive()) {
                throw $lost;
            }

            return 0;
        }
    }
}
