<?php

declare(strict_types=1);

namespace App\Model;

/**
 * What the reloads of one account add up to, read in one query by
 * {@see \App\Repository\BillingReloadRepository::totalsFor()}.
 *
 * The budget is read on every paid call, so the three figures it needs from
 * BBILLING_RELOADS come together: the credit ever paid for, when the first
 * of it was paid, and whether a reload is still open.
 */
final readonly class ReloadTotals
{
    /**
     * @param string            $paid        sum of the paid reloads in euros excluding tax, as a decimal string
     * @param int|null          $firstPaidAt Unix seconds of the first paid reload; null when none was paid
     * @param ReloadStatus|null $open        the state of the reload that holds the open slot; null when the slot is free
     */
    public function __construct(
        public string $paid,
        public ?int $firstPaidAt,
        public ?ReloadStatus $open,
    ) {
    }
}
