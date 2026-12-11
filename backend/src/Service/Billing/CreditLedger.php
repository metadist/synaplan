<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\User;
use App\Repository\BillingReloadRepository;
use App\Repository\CreditPeriodRepository;
use App\Repository\TopupRepository;
use App\Repository\UseLogRepository;

/**
 * The reload credit of an account: what it paid for and has not used yet.
 *
 * Balance = the paid reloads in BBILLING_RELOADS minus the credit the closed
 * billing months used (BUSER_CREDIT_PERIODS). The included budget ends with
 * its month; the credit does not. So when the budget is read in a new
 * billing month, every month that ended without a row is closed here first:
 * what its usage went over the included budget and the top-ups of that month
 * is taken from the credit, and never more than the account held by then.
 *
 * Rows are only added. The unique key of account and month start makes two
 * requests that close the same month harmless: one writes, the other reads
 * the row that was written.
 *
 * Called by {@see CostBudgetCalculator::status()} on every budget check.
 * Months are walked with {@see BillingMonth}, the rule the budget uses.
 */
final readonly class CreditLedger
{
    /** One read closes at most this many months; a longer backlog is finished by the next reads. */
    private const MAX_CLOSES_PER_READ = 120;

    /** The largest amount a DECIMAL(12,6) column of BUSER_CREDIT_PERIODS holds, in millionths of a euro. */
    private const LARGEST_STORED = 999_999_999_999;

    public function __construct(
        private BillingReloadRepository $reloads,
        private CreditPeriodRepository $periods,
        private UseLogRepository $useLog,
        private TopupRepository $topups,
        private BillingMonth $billingMonth,
    ) {
    }

    /**
     * The credit of $user at $now (Unix seconds), after every billing month
     * that ended before $now is closed, and the state of its open reload.
     *
     * @param string $included      the included budget of the account's level today, in euros
     * @param float  $markupPercent the markup the charged cost of a closed month is read with
     */
    public function standing(User $user, int $now, string $included, float $markupPercent): CreditStanding
    {
        $userId = (int) $user->getId();
        $reloads = $this->reloads->totalsFor($userId);
        if (null === $reloads->firstPaidAt) {
            // No reload was ever paid: there is no credit, and no month to close.
            return new CreditStanding(0, $reloads->open);
        }

        $closed = $this->periods->totalsFor($userId);
        // Close the ended months in order, oldest first, up to the running one.
        for ($closes = 0; $closes < self::MAX_CLOSES_PER_READ; ++$closes) {
            // The ledger starts with the month of the first paid reload. After
            // that each month starts where the one before it ended.
            $start = null === $closed->lastEnd
                ? $this->billingMonth->containing($user, $reloads->firstPaidAt)[0]
                : $closed->lastEnd + 1;
            $end = $this->billingMonth->containing($user, $start)[1];
            if ($end >= $now) {
                break;
            }

            $this->close($user, $start, $end, MicroEuro::fromDecimal($closed->creditUsed), $included, $markupPercent, $now);
            // Read again whoever wrote the row: this request or another one.
            $after = $this->periods->totalsFor($userId);
            if ($after->lastEnd === $closed->lastEnd) {
                break;
            }
            $closed = $after;
        }

        return new CreditStanding(
            max(0, MicroEuro::fromDecimal($reloads->paid) - MicroEuro::fromDecimal($closed->creditUsed)),
            $reloads->open,
        );
    }

    /**
     * Writes the row of one ended billing month with the credit it used.
     * Does nothing when another request wrote the row first.
     *
     * @param int $usedBefore the credit all earlier months used, in millionths of a euro
     */
    private function close(User $user, int $start, int $end, int $usedBefore, string $included, float $markupPercent, int $now): void
    {
        $userId = (int) $user->getId();
        $charged = MicroEuro::fromFloat($this->useLog->getTotalCostByUser($userId, $start, $end) * (1.0 + $markupPercent / 100.0));
        $charged = max(-self::LARGEST_STORED, min(self::LARGEST_STORED, $charged));
        $includedBudget = MicroEuro::fromDecimal($included);

        $creditUsed = 0;
        // A month without an included budget had no limit, so it used no
        // credit. Otherwise the top-ups of the month are spent first, and the
        // month takes no more credit than was paid for by its end.
        if ($includedBudget > 0) {
            $heldThen = max(0, MicroEuro::fromDecimal($this->reloads->paidUntil($userId, $end)) - $usedBefore);
            $topups = MicroEuro::fromFloat($this->topups->sumForUserInPeriod($userId, $start, $end));
            $creditUsed = min($heldThen, max(0, $charged - $includedBudget - $topups));
        }

        $this->periods->close($userId, $start, $end, $included, MicroEuro::toDecimal($charged), MicroEuro::toDecimal($creditUsed), $now);
    }
}
