<?php

declare(strict_types=1);

namespace App\Model;

/**
 * What the closed billing months of one account add up to, read in one query
 * by {@see \App\Repository\CreditPeriodRepository::totalsFor()}.
 */
final readonly class CreditPeriodTotals
{
    /**
     * @param string   $creditUsed sum of the credit the closed months used, in euros, as a decimal string
     * @param int|null $lastEnd    Unix seconds at which the latest closed month ended; null when none is closed
     */
    public function __construct(
        public string $creditUsed,
        public ?int $lastEnd,
    ) {
    }
}
