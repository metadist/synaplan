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
 * While a reload is open, every write moves BUPDATED forward and never
 * back, by at least one second. The code that charges reads it as the
 * count of what happened to the reload: it is part of the idempotency key
 * of a charge, and a reload is given up only while it stands where it was
 * read. A paid row holds the second it was paid.
 *
 * Read by {@see \App\Service\Billing\CostBudgetCalculator} on every budget
 * check and by {@see \App\Service\Billing\CreditLedger} when a month closes.
 *
 * @extends ServiceEntityRepository<BillingReload>
 */
class BillingReloadRepository extends ServiceEntityRepository
{
    /** The width of BERROR_CODE. */
    private const ERROR_CODE_LENGTH = 64;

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
     * How many automatic reloads that were started between $from and $to
     * (Unix seconds, inclusive) ended without a charge: given up because
     * the payment provider did not carry them out, or ended by the person.
     */
    public function countGivenUpAutomaticInPeriod(int $userId, int $from, int $to): int
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "SELECT COUNT(*) FROM BBILLING_RELOADS
              WHERE BUSERID = :user AND BTRIGGER = :trigger AND BSTATUS = 'void' AND BCREATED >= :from AND BCREATED <= :to"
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
     * The automatic reload the account started last, whatever became of
     * it, read fresh from the database. Null when it never had one.
     */
    public function latestAutomaticFor(int $userId): ?BillingReload
    {
        $reload = $this->createQueryBuilder('r')
            ->where('r.userId = :user')
            ->andWhere('r.trigger = :trigger')
            ->setParameter('user', $userId)
            ->setParameter('trigger', ReloadTrigger::Auto)
            ->orderBy('r.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $reload instanceof BillingReload ? $reload : null;
    }

    /**
     * The reloads of the account a person is shown, newest first: the paid
     * ones and the one that is open. A reload that was given up is left
     * out: nothing was paid for it.
     *
     * @return list<BillingReload>
     */
    public function recentFor(int $userId, int $limit): array
    {
        /** @var list<BillingReload> $rows */
        $rows = $this->createQueryBuilder('r')
            ->where('r.userId = :user')
            ->andWhere('r.status <> :void')
            ->setParameter('user', $userId)
            ->setParameter('void', ReloadStatus::Void)
            ->orderBy('r.id', 'DESC')
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $rows;
    }

    /** One reload, read fresh from the database, or null when the id names none. */
    public function byId(int $id): ?BillingReload
    {
        $reload = $this->createQueryBuilder('r')
            ->where('r.id = :id')
            ->setParameter('id', $id)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $reload instanceof BillingReload ? $reload : null;
    }

    /**
     * The reload $id, when it is open and holds this invoice: the one
     * reading a charge is made on. One statement asks the database for all
     * three, so the answer is not put together from an older reading. Null
     * when the row is closed, holds no invoice yet, or holds another one.
     */
    public function openHolding(int $id, string $stripeInvoiceId): ?BillingReload
    {
        $reload = $this->createQueryBuilder('r')
            ->where('r.id = :id')
            ->andWhere('r.open = true')
            ->andWhere('r.stripeInvoiceId = :invoice')
            ->setParameter('id', $id)
            ->setParameter('invoice', $stripeInvoiceId)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $reload instanceof BillingReload ? $reload : null;
    }

    /**
     * Stores the invoice of an open reload, and the page where the person
     * can pay it once the invoice has one. A reload takes one invoice and
     * keeps it: false when the row is no longer open or already holds
     * another invoice. The caller must then take the invoice back, because
     * nothing may be paid for a reload that is closed.
     *
     * BUPDATED always moves forward here, also twice within one second. So
     * a row that matches is a row that changed, and the count of changed
     * rows says whether the reload took the invoice.
     */
    public function attachInvoice(int $id, string $stripeInvoiceId, ?string $hostedUrl, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BBILLING_RELOADS
                SET BSTRIPE_INVOICE_ID = :invoice, BHOSTED_URL = COALESCE(:url, BHOSTED_URL), BUPDATED = GREATEST(:at, BUPDATED + 1)
              WHERE BID = :id AND BOPEN = 1 AND (BSTRIPE_INVOICE_ID IS NULL OR BSTRIPE_INVOICE_ID = :same)'
        );
        $statement->bindValue('invoice', $stripeInvoiceId);
        $statement->bindValue('same', $stripeInvoiceId);
        $statement->bindValue('url', $hostedUrl);
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Turns a reload that is not paid yet into a paid one. That is an open
     * reload, which is pending, failed, or waiting for the person: an
     * invoice can still be paid after a charge failed. Its open slot is
     * freed. It is also a reload that was given up: its invoice can turn
     * out paid after all, when an answer of the provider was lost, and the
     * money that arrived is credited. Such a row holds no slot, so a reload
     * the account started in the meantime is not touched.
     *
     * True when this call did it. False when the row is paid already, when
     * it holds another invoice, or when the invoice already paid another
     * reload: then nothing is credited a second time.
     *
     * @param string|null $credit the credit in euros excluding tax when it is not the amount the row was started with
     */
    public function markPaid(int $id, string $stripeInvoiceId, int $at, ?string $credit = null): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'paid', BOPEN = NULL, BSTRIPE_INVOICE_ID = :invoice, BAMOUNT = COALESCE(:credit, BAMOUNT), BUPDATED = :at
              WHERE BID = :id AND BSTATUS IN ('pending', 'failed', 'action_required', 'void')
                AND (BSTRIPE_INVOICE_ID IS NULL OR BSTRIPE_INVOICE_ID = :same)"
        );
        $statement->bindValue('invoice', $stripeInvoiceId);
        $statement->bindValue('same', $stripeInvoiceId);
        $statement->bindValue('credit', $credit);
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);
        try {
            return 1 === $statement->executeStatement();
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * Records that the charge of an open reload was refused, with the
     * reason. The reload keeps its slot and its invoice, which can still be
     * paid. Called with the answer to a charge this install just made, so it
     * also moves a reload that was waiting for the person. BUPDATED moves
     * forward every time, also when the reload had failed before: it is
     * part of the key of the next charge, and a new attempt needs a new
     * key. False when the row is paid or void.
     */
    public function markFailed(int $id, string $errorCode, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'failed', BERROR_CODE = :code, BUPDATED = GREATEST(:at, BUPDATED + 1)
              WHERE BID = :id AND BSTATUS IN ('pending', 'failed', 'action_required')"
        );
        $statement->bindValue('code', mb_substr($errorCode, 0, self::ERROR_CODE_LENGTH));
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Records that an attempt to charge an open reload is over without
     * moving its state: the provider answered the charge with an error of
     * its own. Only BUPDATED moves forward, so the next attempt is sent
     * under a new key. False when the row is closed.
     */
    public function noteAttempt(int $id, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'UPDATE BBILLING_RELOADS SET BUPDATED = GREATEST(:at, BUPDATED + 1) WHERE BID = :id AND BOPEN = 1'
        );
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Makes a reload that failed or waited for the person pending again,
     * directly before it is charged once more: the retry is the attempt that
     * runs now. Its old error goes and BUPDATED moves forward. So Stripe's
     * report about this attempt finds it pending ({@see noteFailedAttempt()}),
     * also when the report arrives before the answer to the charge. A paid
     * or a void reload stays as it is, and so does one that is pending
     * already. False when nothing changed.
     */
    public function markRetrying(int $id, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'pending', BERROR_CODE = NULL, BUPDATED = GREATEST(:at, BUPDATED + 1)
              WHERE BID = :id AND BSTATUS IN ('failed', 'action_required')"
        );
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Moves a reload to pending when Stripe accepted a charge of it and has
     * not settled the payment yet, but only while the row is still as the
     * charge read it, with BUPDATED at $seenUpdated. A retry is pending
     * already when it is sent ({@see markRetrying()}), so this changes a
     * row only when something put it back before the charge was sent.
     * Stripe's report about the payment can arrive before the answer to the
     * charge. It moves BUPDATED, so the state it wrote is kept here. False
     * when nothing changed.
     */
    public function markProcessing(int $id, int $seenUpdated, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'pending', BERROR_CODE = NULL, BUPDATED = GREATEST(:at, BUPDATED + 1)
              WHERE BID = :id AND BSTATUS IN ('failed', 'action_required') AND BUPDATED = :seen"
        );
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('seen', $seenUpdated, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Records a failed payment that Stripe reported by itself. Stripe
     * reports one for a declined card and also for a payment the bank wants
     * confirmed, in no fixed order with the other events. So only a pending
     * reload moves: one that waits for the person stays as it is, and one
     * that failed keeps the reason it has. A retry is pending from before
     * its charge is sent ({@see markRetrying()}), so its report is never
     * missed. False when nothing changed.
     */
    public function noteFailedAttempt(int $id, string $errorCode, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'failed', BERROR_CODE = :code, BUPDATED = GREATEST(:at, BUPDATED + 1)
              WHERE BID = :id AND BSTATUS = 'pending'"
        );
        $statement->bindValue('code', mb_substr($errorCode, 0, self::ERROR_CODE_LENGTH));
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Records that an open reload waits for the person: they pay the
     * invoice on its page, with a confirmation their bank asks for or with
     * a payment method they enter there. BUPDATED moves forward every time,
     * as in {@see markFailed()}. False when the row is paid or void.
     */
    public function markActionRequired(int $id, ?string $hostedUrl, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'action_required', BHOSTED_URL = COALESCE(:url, BHOSTED_URL), BERROR_CODE = NULL, BUPDATED = GREATEST(:at, BUPDATED + 1)
              WHERE BID = :id AND BSTATUS IN ('pending', 'failed', 'action_required')"
        );
        $statement->bindValue('url', $hostedUrl);
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Gives an open reload up and frees the open slot: its invoice was never
     * made, or it was voided. A void reload adds nothing to the budget. When
     * its invoice turns out paid after all, {@see markPaid()} credits it.
     * False when the row is paid or void already.
     */
    public function markVoid(int $id, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'void', BOPEN = NULL, BUPDATED = :at
              WHERE BID = :id AND BSTATUS IN ('pending', 'failed', 'action_required')"
        );
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Ends an open reload whose invoice is paid and will never be credit,
     * with the reason, and frees the open slot. A paid invoice cannot be
     * voided at Stripe, so without this the reload would keep the slot for
     * good. The row reads as void and adds nothing to the budget. False
     * when the row is closed or holds another invoice.
     */
    public function markUncredited(int $id, string $stripeInvoiceId, string $errorCode, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'void', BOPEN = NULL, BERROR_CODE = :code, BUPDATED = :at
              WHERE BID = :id AND BOPEN = 1 AND (BSTRIPE_INVOICE_ID IS NULL OR BSTRIPE_INVOICE_ID = :same)"
        );
        $statement->bindValue('code', mb_substr($errorCode, 0, self::ERROR_CODE_LENGTH));
        $statement->bindValue('same', $stripeInvoiceId);
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /**
     * Gives an open reload up on a reading of it: only while the row is
     * still as it was read, with BUPDATED at $seenUpdated. Every step of a
     * request that works on a reload moves BUPDATED, so a reload somebody
     * went on with in the meantime is left alone. False when the row moved
     * or is closed.
     */
    public function markVoidUnlessMoved(int $id, int $seenUpdated, int $at): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "UPDATE BBILLING_RELOADS
                SET BSTATUS = 'void', BOPEN = NULL, BUPDATED = :at
              WHERE BID = :id AND BOPEN = 1 AND BUPDATED = :seen"
        );
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->bindValue('seen', $seenUpdated, ParameterType::INTEGER);
        $statement->bindValue('id', $id, ParameterType::INTEGER);

        return 1 === $statement->executeStatement();
    }

    /** Removes every reload of the account. Called when the account is erased. */
    public function deleteForUser(int $userId): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('DELETE FROM BBILLING_RELOADS WHERE BUSERID = :user');
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->executeStatement();
    }
}
