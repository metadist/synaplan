<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CreditPeriodRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One closed billing month of an account that holds reload credit: what the
 * month's budget included, what was charged, and how much credit that used.
 *
 * The table is append-only. A row is written once, after its month has
 * ended, by {@see \App\Service\Billing\CreditLedger}, and never changed. So
 * the credit an account holds can be checked at any time: the paid reloads
 * in BBILLING_RELOADS minus the BCREDIT_USED of these rows.
 *
 * The account and the start of the month are the key. Two requests that
 * close the same month at once write one row. The row is written with plain
 * SQL by {@see CreditPeriodRepository}; the mapping is read-only.
 */
#[ORM\Entity(repositoryClass: CreditPeriodRepository::class, readOnly: true)]
#[ORM\Table(name: 'BUSER_CREDIT_PERIODS')]
class CreditPeriod
{
    #[ORM\Id]
    #[ORM\Column(name: 'BUSERID', type: 'bigint')]
    private int $userId;

    /** First second of the month, in Unix seconds. */
    #[ORM\Id]
    #[ORM\Column(name: 'BPERIOD_START', type: 'bigint')]
    private int $periodStart;

    /** Last second of the month, in Unix seconds. */
    #[ORM\Column(name: 'BPERIOD_END', type: 'bigint')]
    private int $periodEnd;

    /** The included budget of the account's plan when the month was closed, in euros. 0.00 means no limit. */
    #[ORM\Column(name: 'BINCLUDED', type: 'decimal', precision: 10, scale: 2)]
    private string $included;

    /** The usage of the month as charged: provider cost plus markup, in euros. */
    #[ORM\Column(name: 'BCHARGED', type: 'decimal', precision: 12, scale: 6)]
    private string $charged;

    /** The reload credit the month used, in euros. */
    #[ORM\Column(name: 'BCREDIT_USED', type: 'decimal', precision: 12, scale: 6)]
    private string $creditUsed;

    /** When the row was written, in Unix seconds. */
    #[ORM\Column(name: 'BCREATED', type: 'bigint')]
    private int $created;

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getPeriodStart(): int
    {
        return $this->periodStart;
    }

    public function getPeriodEnd(): int
    {
        return $this->periodEnd;
    }

    public function getIncluded(): string
    {
        return $this->included;
    }

    public function getCharged(): string
    {
        return $this->charged;
    }

    public function getCreditUsed(): string
    {
        return $this->creditUsed;
    }

    public function getCreated(): int
    {
        return $this->created;
    }
}
