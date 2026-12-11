<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BillingReload;
use App\Model\ReloadStatus;
use App\Model\ReloadTotals;
use App\Model\ReloadTrigger;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The budget reloads in BBILLING_RELOADS.
 *
 * Rows are written with plain SQL, one statement each, so that the two
 * unique keys of the table decide a race and not the order of two requests:
 * one open reload per account, one row per invoice. The state names in the
 * statements are the values of {@see ReloadStatus}.
 *
 * Read by {@see \App\Service\Billing\CostBudgetCalculator} on every budget
 * check and by {@see \App\Service\Billing\CreditLedger} when a month closes.
 *
 * @extends ServiceEntityRepository<BillingReload>
 */
class BillingReloadRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BillingReload::class);
    }

    /**
     * The credit the account ever paid for, when the first of it was paid,
     * and the state of its open reload, in one query.
     */
    public function totalsFor(int $userId): ReloadTotals
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN BSTATUS = 'paid' THEN BAMOUNT ELSE 0 END), 0) AS paid,
                    MIN(CASE WHEN BSTATUS = 'paid' THEN BUPDATED END) AS first_paid_at,
                    MAX(CASE WHEN BOPEN = 1 THEN BSTATUS END) AS open_status
               FROM BBILLING_RELOADS
              WHERE BUSERID = :user"
        );
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $row = $statement->executeQuery()->fetchAssociative() ?: [];

        return new ReloadTotals(
            (string) ($row['paid'] ?? '0.00'),
            isset($row['first_paid_at']) ? (int) $row['first_paid_at'] : null,
            isset($row['open_status']) ? ReloadStatus::tryFrom((string) $row['open_status']) : null,
        );
    }

    /**
     * The credit paid for up to and including $until (Unix seconds), in
     * euros as a decimal string. A paid row is not changed again, so its
     * BUPDATED is the moment it was paid.
     */
    public function paidUntil(int $userId, int $until): string
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "SELECT COALESCE(SUM(BAMOUNT), 0) FROM BBILLING_RELOADS WHERE BUSERID = :user AND BSTATUS = 'paid' AND BUPDATED <= :until"
        );
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('until', $until, ParameterType::INTEGER);

        return (string) $statement->executeQuery()->fetchOne();
    }

    /**
     * How many automatic reloads were started between $from and $to (Unix
     * seconds, inclusive). A reload by hand and a voided one do not count.
     */
    public function countAutomaticInPeriod(int $userId, int $from, int $to): int
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "SELECT COUNT(*) FROM BBILLING_RELOADS
              WHERE BUSERID = :user AND BTRIGGER = :trigger AND BSTATUS <> 'void' AND BCREATED >= :from AND BCREATED <= :to"
        );
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('trigger', ReloadTrigger::Auto->value);
        $statement->bindValue('from', $from, ParameterType::INTEGER);
        $statement->bindValue('to', $to, ParameterType::INTEGER);

        return (int) $statement->executeQuery()->fetchOne();
    }

    /**
     * The reload that holds the account's open slot, read fresh from the
     * database, or null when the slot is free.
     */
    public function openFor(int $userId): ?BillingReload
    {
        $reload = $this->createQueryBuilder('r')
            ->where('r.userId = :user')
            ->andWhere('r.open = true')
            ->setParameter('user', $userId)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $reload instanceof BillingReload ? $reload : null;
    }

    /**
     * Starts a reload: one pending row that takes the account's open slot.
     * Returns its id, or null when the account already has an open reload.
     * A write that loses against another one on a database cluster is null
     * too: no reload was started, and the caller must not charge. Inside a
     * transaction that lost write is passed on, because the database has
     * rolled the transaction back by then.
     *
     * @param string $amount the credit in euros excluding tax, as a decimal string
     */
    public function open(int $userId, string $amount, ReloadTrigger $trigger, int $at): ?int
    {
        $connection = $this->getEntityManager()->getConnection();
        $statement = $connection->prepare(
            "INSERT INTO BBILLING_RELOADS (BUSERID, BAMOUNT, BSTATUS, BTRIGGER, BOPEN, BCREATED, BUPDATED)
             VALUES (:user, :amount, 'pending', :trigger, 1, :created, :updated)"
        );
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('amount', $amount);
        $statement->bindValue('trigger', $trigger->value);
        $statement->bindValue('created', $at, ParameterType::INTEGER);
        $statement->bindValue('updated', $at, ParameterType::INTEGER);
        try {
            $statement->executeStatement();
        } catch (UniqueConstraintViolationException) {
            // The pair of account and BOPEN = 1 exists: the slot is taken.
            return null;
        } catch (RetryableException $lost) {
            // Another writer is taking the slot at this moment.
            if ($connection->isTransactionActive()) {
                throw $lost;
            }

            return null;
        }

        return (int) $connection->lastInsertId();
    }

    /**
     * Turns an open reload into a paid one and frees the open slot. Open
     * is pending, failed, or waiting for the person: an invoice can still be
     * paid after a charge failed. True when this call did it. False when the
     * row is paid already or void, or when the invoice already paid another
     * reload: then nothing is credited a second time.
     */
    public function markPaid(int $id, string $stripeInvoiceId, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'paid', BOPEN = NULL, BSTRIPE_INVOICE_ID = :invoice, BUPDATED = :at
              WHERE BID = :id AND BSTATUS IN ('pending', 'failed', 'action_required')"
        );
        $statement->bindValue('invoice', $stripeInvoiceId);
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);
        try {
            return 1 === $statement->executeStatement();
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /** Removes every reload of the account. Called when the account is erased. */
    public function deleteForUser(int $userId): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('DELETE FROM BBILLING_RELOADS WHERE BUSERID = :user');
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->executeStatement();
    }
}
