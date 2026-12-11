<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\BillingReload;
use App\Model\ReloadStatus;

/**
 * Where a reload stands after the person started or retried it: the body
 * of `POST /api/v1/subscription/reload/now` and `…/retry`
 * ({@see \App\DTO\ReloadChargeView}).
 *
 * It is read from the row in BBILLING_RELOADS after the work is done, so it
 * says what is stored and not what the code meant to store. A reload that
 * was given up reads as `none`: nothing is in flight any more.
 *
 * It names its reload. The app sends that id back with its next question,
 * so it is told about the reload it started, also after somebody else
 * finished it: Stripe's event may have credited it before the person
 * clicks "I have paid".
 */
final readonly class ReloadOutcome
{
    /**
     * @param string      $state            `paid`, `pending`, `action_required`, `failed`, or `none`
     * @param int|null    $reloadId         the reload this is about; null when there is none
     * @param int         $amountEur        the whole euros the reload charges
     * @param float|null  $creditEur        the euros added to the budget, excluding tax; null unless paid
     * @param string|null $hostedInvoiceUrl where the person pays the invoice themselves; null once it is paid or given up
     * @param string|null $errorCode        why the charge failed; `paid_not_credited` for a reload that ended because its paid invoice gave no credit
     */
    public function __construct(
        public string $state,
        public ?int $reloadId,
        public int $amountEur,
        public ?float $creditEur = null,
        public ?string $hostedInvoiceUrl = null,
        public ?string $errorCode = null,
    ) {
    }

    /**
     * The outcome a stored reload shows.
     *
     * @param int $amountEur the amount the reload was started with; a paid row holds the credit instead
     */
    public static function of(?BillingReload $reload, int $amountEur): self
    {
        if (null === $reload) {
            return new self(ReloadStatus::NO_RELOAD, null, $amountEur);
        }
        $id = (int) $reload->getId();
        if (ReloadStatus::Void === $reload->getStatus()) {
            // Given up. The one reason the person is told: its invoice was paid and gave no credit.
            $uncredited = ReloadCredit::NOT_CREDITED === $reload->getErrorCode();

            return new self(ReloadStatus::NO_RELOAD, $id, $amountEur, null, null, $uncredited ? ReloadCredit::NOT_CREDITED : null);
        }
        if (ReloadStatus::Paid === $reload->getStatus()) {
            return new self(ReloadStatus::Paid->value, $id, $amountEur, (float) $reload->getAmount());
        }

        return new self($reload->getStatus()->value, $id, $amountEur, null, $reload->getHostedUrl(), $reload->getErrorCode());
    }

    /**
     * The body of the answer to a reload call, as {@see \App\DTO\ReloadChargeView} describes it.
     *
     * @return array{state: string, reload_id: int|null, amount_eur: int, credit_eur: float|null, hosted_invoice_url: string|null, error_code: string|null}
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'reload_id' => $this->reloadId,
            'amount_eur' => $this->amountEur,
            'credit_eur' => $this->creditEur,
            'hosted_invoice_url' => $this->hostedInvoiceUrl,
            'error_code' => $this->errorCode,
        ];
    }
}
