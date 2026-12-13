<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CreditPeriodRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One billing month of an account that holds reload credit: what the month's
 * budget included, what was charged, and how much credit that used.
 *
 * The row is written when the budget is first read in its month. While the
 * month runs, BINCLUDED follows the included budget of the account's plan,
 * and the two figures of the close are NULL. After the month has ended they
 * are filled once and the row is not changed again. So the credit an account
 * holds can be checked at any time: the paid reloads in BBILLING_RELOADS
 * minus the BCREDIT_USED of the closed rows.
 *
 * The account and the start of the month are the key, so a month has one
 * row whoever writes first. Rows are written with plain SQL by
 * {@see CreditPeriodRepository} for {@see \App\Service\Billing\CreditLedger};
 * the mapping is read-only.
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

    /** The included budget the account's plan last had in this month, in euros. 0.00 means no limit. */
    #[ORM\Column(name: 'BINCLUDED', type: 'decimal', precision: 10, scale: 2)]
    private string $included;

    /** The usage of the month as charged: provider cost plus markup, in euros. Null while the month is open. */
    #[ORM\Column(name: 'BCHARGED', type: 'decimal', precision: 12, scale: 6, nullable: true)]
    private ?string $charged = null;

    /** The reload credit the month used, in euros. Null while the month is open. */
    #[ORM\Column(name: 'BCREDIT_USED', type: 'decimal', precision: 12, scale: 6, nullable: true)]
    private ?string $creditUsed = null;

    /** When the row was first written, in Unix seconds. */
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

    public function getCharged(): ?string
    {
        return $this->charged;
    }

    public function getCreditUsed(): ?string
    {
        return $this->creditUsed;
    }

    public function getCreated(): int
    {
        return $this->created;
    }
}
