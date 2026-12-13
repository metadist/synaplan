<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Model\ReloadStatus;

/**
 * Where an account's reload credit stands, as {@see CreditLedger::standing()}
 * hands it to {@see CostBudgetCalculator}.
 */
final readonly class CreditStanding
{
    /**
     * @param int               $balance     the credit the account holds, in millionths of a euro ({@see MicroEuro}); never negative
     * @param ReloadStatus|null $open        the state of the reload that is in flight; null when none is
     * @param int|null          $closedUntil the last second of the last billing month the ledger has closed; null when it closed none
     */
    public function __construct(
        public int $balance,
        public ?ReloadStatus $open,
        public ?int $closedUntil = null,
    ) {
    }
}
