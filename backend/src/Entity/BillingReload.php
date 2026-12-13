<?php

declare(strict_types=1);

namespace App\Entity;

use App\Model\ReloadStatus;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One reload of a usage budget: an amount of credit a person buys on top of
 * what their plan includes.
 *
 * Only a paid reload is credit. The credit does not end with the billing
 * month; {@see \App\Service\Billing\CreditLedger} counts what is left of it.
 *
 * Two unique keys carry the money rules. The pair of account and BOPEN allows
 * one open reload per account: BOPEN is 1 while the reload is pending, failed
 * or waiting for the person, and NULL afterwards, and the database accepts
 * any number of NULLs. The invoice id is unique, so one invoice is one row.
 *
 * Rows are written with plain SQL by {@see BillingReloadRepository}, so this
 * class only reads them, and the mapping is read-only: the ORM never writes
 * an object of it back.
 */
#[ORM\Entity(repositoryClass: BillingReloadRepository::class, readOnly: true)]
#[ORM\Table(name: 'BBILLING_RELOADS')]
#[ORM\UniqueConstraint(name: 'uniq_reload_invoice', columns: ['BSTRIPE_INVOICE_ID'])]
#[ORM\UniqueConstraint(name: 'uniq_reload_open', columns: ['BUSERID', 'BOPEN'])]
class BillingReload
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BUSERID', type: 'bigint')]
    private int $userId;

    /** The credit in euros, excluding tax. */
    #[ORM\Column(name: 'BAMOUNT', type: 'decimal', precision: 10, scale: 2)]
    private string $amount;

    #[ORM\Column(name: 'BSTATUS', length: 32, enumType: ReloadStatus::class)]
    private ReloadStatus $status;

    #[ORM\Column(name: 'BTRIGGER', length: 16, enumType: ReloadTrigger::class)]
    private ReloadTrigger $trigger;

    /** True while the reload takes the account's open slot, null afterwards. Never false. */
    #[ORM\Column(name: 'BOPEN', type: 'boolean', nullable: true)]
    private ?bool $open = null;

    #[ORM\Column(name: 'BSTRIPE_INVOICE_ID', length: 255, nullable: true)]
    private ?string $stripeInvoiceId = null;

    /** The payment page of the invoice, for a reload the person has to finish there. */
    #[ORM\Column(name: 'BHOSTED_URL', length: 2048, nullable: true)]
    private ?string $hostedUrl = null;

    #[ORM\Column(name: 'BERROR_CODE', length: 64, nullable: true)]
    private ?string $errorCode = null;

    /** When the reload was started, in Unix seconds. */
    #[ORM\Column(name: 'BCREATED', type: 'bigint')]
    private int $created;

    /** When the state last changed, in Unix seconds. For a paid reload: when it was paid. */
    #[ORM\Column(name: 'BUPDATED', type: 'bigint')]
    private int $updated;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getAmount(): string
    {
        return $this->amount;
    }

    public function getStatus(): ReloadStatus
    {
        return $this->status;
    }

    public function getTrigger(): ReloadTrigger
    {
        return $this->trigger;
    }

    public function isOpen(): bool
    {
        return true === $this->open;
    }

    public function getStripeInvoiceId(): ?string
    {
        return $this->stripeInvoiceId;
    }

    public function getHostedUrl(): ?string
    {
        return $this->hostedUrl;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getCreated(): int
    {
        return $this->created;
    }

    public function getUpdated(): int
    {
        return $this->updated;
    }
}
