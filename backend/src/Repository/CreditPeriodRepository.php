<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CreditPeriod;
use App\Model\CreditPeriodTotals;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The closed billing months in BUSER_CREDIT_PERIODS. Rows are only added,
 * with plain SQL, so the key of account and month start decides which of two
 * requests that close the same month writes it.
 *
 * Used by {@see \App\Service\Billing\CreditLedger} alone.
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
     * latest closed month.
     */
    public function totalsFor(int $userId): CreditPeriodTotals
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT COALESCE(SUM(BCREDIT_USED), 0) AS credit_used, MAX(BPERIOD_END) AS last_end FROM BUSER_CREDIT_PERIODS WHERE BUSERID = :user'
        );
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $row = $statement->executeQuery()->fetchAssociative() ?: [];

        return new CreditPeriodTotals(
            (string) ($row['credit_used'] ?? '0.000000'),
            isset($row['last_end']) ? (int) $row['last_end'] : null,
        );
    }

    /**
     * Writes the row of one ended month. False when the month already has
     * its row: another request closed it first, and its figures stand. On a
     * database cluster the request that loses can be told "deadlock" in
     * place of "duplicate key"; that is the same lost write.
     *
     * @param string $included   the plan's included budget in euros, two decimals
     * @param string $charged    the charged usage of the month in euros, six decimals
     * @param string $creditUsed the credit the month used in euros, six decimals
     */
    public function close(int $userId, int $periodStart, int $periodEnd, string $included, string $charged, string $creditUsed, int $at): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        $statement = $connection->prepare(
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
        try {
            $statement->executeStatement();
        } catch (UniqueConstraintViolationException) {
            return false;
        } catch (RetryableException $lost) {
            // Inside a transaction the database has rolled everything back:
            // the caller of that transaction has to know.
            if ($connection->isTransactionActive()) {
                throw $lost;
            }

            return false;
        }

        return true;
    }
}
