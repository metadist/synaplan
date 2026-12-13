<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\User;
use App\Repository\BillingReloadRepository;
use App\Repository\CreditPeriodRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Repository\UseLogRepository;
use App\Service\Iam\LevelGrantService;
use App\Service\Iam\LevelGrantSource;
use Psr\Log\LoggerInterface;

/**
 * The reload credit of an account: what it paid for and has not used yet.
 *
 * Balance = the paid reloads in BBILLING_RELOADS minus the credit the closed
 * billing months used (BUSER_CREDIT_PERIODS). The included budget ends with
 * its month; the credit does not. So when the budget is read in a new
 * billing month, every month that ended is closed here first: what its usage
 * went over its included budget and the top-ups of that month is taken from
 * the credit, and never more than the account held by then.
 *
 * A month is closed with the included budget it had itself, not with the one
 * of the day the close runs. For that the running month has an open row that
 * keeps the included budget of the account's plan; every budget read brings
 * it up to date, with a write only when the figure changed. A downgrade at
 * the turn of the month, a subscription that ended, or an operator who edits
 * a plan afterwards then does not change what the ended month used.
 *
 * Two things are not remembered. A month in which the budget was never read
 * has no row, and it closes with the included budget of the day it is
 * closed; when it ended before the account's subscription began, with the
 * budget of the level the account has without that subscription, which may
 * be the free one. And the markup is the one of the day of the close, for
 * every month: the row has no place for it.
 *
 * A month that has a row ends where the row says, also when the billing day
 * of the account moved since the row was written: a recorded month is never
 * cut short or stretched, and it keeps one included budget. The days from its
 * end to the first billing day after the move are a month of their own. The
 * running month of the budget starts after the last closed month for the
 * same reason ({@see CreditStanding::$closedUntil}), so no usage counts in a
 * closed month and in the running one.
 *
 * Two requests that close the same month are harmless: the database lets one
 * of them write, and the other reads what was written. A close that nobody
 * wrote, because the write was lost, leaves the read without credit: the
 * balance it would answer has not taken that month off yet. The read logs a
 * warning with the account id and answers no credit, and the next read
 * tries the close again.
 *
 * A month whose charged usage or included budget is above what a row of
 * BUSER_CREDIT_PERIODS stores counts all the credit it could take as used,
 * and logs a warning: its figures would be cut, and a cut figure could take
 * less credit than the month used.
 *
 * A usage row stored after its month was closed is not counted by that
 * close. The window is the time between stamping one usage row and storing
 * it, at the moment a month ends, so at most the cost of the requests in
 * flight then.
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
        private SubscriptionRepository $plans,
        private LevelGrantService $levelGrants,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The credit of $user at $now (Unix seconds), after every billing month
     * that ended before $now is closed, the state of its open reload, and
     * where the last closed month ends. No credit when one of those months
     * could not be closed. Also keeps the included budget of the running
     * month for its close.
     *
     * @param string $included      the included budget of the account's plan today, in euros
     * @param float  $markupPercent the markup the charged cost of a closed month is read with
     */
    public function standing(User $user, int $now, string $included, float $markupPercent): CreditStanding
    {
        $userId = (int) $user->getId();
        $reloads = $this->reloads->totalsFor($userId);
        if (null === $reloads->firstPaidAt) {
            // No reload was ever paid: there is no credit, and no month to keep.
            return new CreditStanding(0, $reloads->open);
        }

        $closed = $this->periods->totalsFor($userId);
        // Walk the months in order, oldest first, up to the running one.
        for ($closes = 0; $closes < self::MAX_CLOSES_PER_READ; ++$closes) {
            // The ledger starts with its first open row, or else with the month
            // of the first paid reload. After that each month starts where the
            // one before it ended.
            $open = $this->periods->openMonthFrom($userId, null === $closed->lastEnd ? 0 : $closed->lastEnd + 1);
            $start = null === $closed->lastEnd
                ? ($open['start'] ?? $this->billingMonth->containing($user, $reloads->firstPaidAt)[0])
                : $closed->lastEnd + 1;
            $row = null !== $open && $open['start'] === $start ? $open : null;
            // A month that has a row ends where the row says, whatever the billing day is now.
            $end = $row['end'] ?? $this->billingMonth->containing($user, $start)[1];
            $kept = $row['included'] ?? null;
            if ($end >= $now) {
                $this->keep($userId, $start, $end, $kept, $included, $now);
                break;
            }

            $this->close(
                $user,
                $start,
                $end,
                MicroEuro::fromDecimal($closed->creditUsed),
                $kept,
                $kept ?? $this->includedOfAMonthWithoutRow($user, $end, $included),
                $markupPercent,
                $now,
            );
            // Read again whoever wrote the row: this request or another one.
            $after = $this->periods->totalsFor($userId);
            if ($after->lastEnd === $closed->lastEnd) {
                // Nobody closed the month: the balance would still hold what it used.
                $this->logger->warning('A billing month of the reload credit could not be closed; this read counts no credit.', [
                    'user_id' => $userId,
                    'period_start' => $start,
                ]);

                return new CreditStanding(0, $reloads->open, $closed->lastEnd);
            }
            $closed = $after;
        }

        return new CreditStanding(
            max(0, MicroEuro::fromDecimal($reloads->paid) - MicroEuro::fromDecimal($closed->creditUsed)),
            $reloads->open,
            $closed->lastEnd,
        );
    }

    /**
     * Makes the open row of the running month hold today's included budget.
     * Writes the row at the first read of the month, and after that only
     * when the figure changed.
     *
     * @param string|null $kept the included budget the row holds; null when the month has no open row
     */
    private function keep(int $userId, int $start, int $end, ?string $kept, string $included, int $now): void
    {
        if (null === $kept) {
            $this->periods->open($userId, $start, $end, $included, $now);

            return;
        }
        if (MicroEuro::fromDecimal($kept) !== MicroEuro::fromDecimal($included)) {
            $this->periods->follow($userId, $start, $included);
        }
    }

    /**
     * The included budget an ended month without a row is closed with: the
     * one of today, or, when the month ended before the account's
     * subscription began, the one of the level the account has without that
     * subscription. A level without a plan row has none. The subscription
     * began at its first start, which a renewal does not move; a record
     * written before that was kept has only the start of its running period.
     *
     * @param string $includedToday the included budget of the account's plan today, in euros
     */
    private function includedOfAMonthWithoutRow(User $user, int $end, string $includedToday): string
    {
        $subscription = $user->getSubscriptionData();
        $began = $subscription[StripeEntitlement::FIRST_START_KEY] ?? $subscription['subscription_start'] ?? null;
        if (!is_numeric($began) || $end >= (int) $began) {
            return $includedToday;
        }

        $source = in_array($user->getSubscriptionSource(), ['apple', 'google'], true) ? LevelGrantSource::IAP : LevelGrantSource::STRIPE;
        $plan = $this->plans->findOneBy(['level' => $this->levelGrants->projectWithout($user, $source)]);

        return number_format($plan ? (float) $plan->getCostBudgetMonthly() : 0.0, 2, '.', '');
    }

    /**
     * Closes one ended billing month with the credit it used. Does nothing
     * when another request closed it first.
     *
     * @param int         $usedBefore the credit all earlier months used, in millionths of a euro
     * @param string|null $kept       the included budget the month's open row kept; null when the month has no row
     * @param string      $included   what the month is closed with: $kept, or the figure of a month without a row
     */
    private function close(User $user, int $start, int $end, int $usedBefore, ?string $kept, string $included, float $markupPercent, int $now): void
    {
        $userId = (int) $user->getId();
        $charged = MicroEuro::fromFloat($this->useLog->getTotalCostByUser($userId, $start, $end) * (1.0 + $markupPercent / 100.0));
        $includedBudget = MicroEuro::fromDecimal($included);

        $creditUsed = 0;
        // A month without an included budget had no limit, so it used no
        // credit. Otherwise the top-ups of the month are spent first, and the
        // month takes no more credit than was paid for by its end.
        if ($includedBudget > 0) {
            $heldThen = max(0, MicroEuro::fromDecimal($this->reloads->paidUntil($userId, $end)) - $usedBefore);
            if ($charged > self::LARGEST_STORED || $includedBudget > self::LARGEST_STORED) {
                // A figure the ledger cannot store is not worked out on a cut
                // copy: the month takes all the credit it could.
                $this->logger->warning('A billing month of the reload credit is above what the ledger stores; it counts all credit as used.', [
                    'user_id' => $userId,
                    'period_start' => $start,
                ]);
                $creditUsed = $heldThen;
            } else {
                $topups = MicroEuro::fromFloat($this->topups->sumForUserInPeriod($userId, $start, $end));
                $creditUsed = min($heldThen, max(0, $charged - $includedBudget - $topups));
            }
        }

        // The row keeps what was charged up to the largest figure its column holds.
        $chargedStored = MicroEuro::toDecimal(max(-self::LARGEST_STORED, min(self::LARGEST_STORED, $charged)));
        // A month that was read while it ran has its row; one that was not gets it now.
        if (null === $kept) {
            $this->periods->addClosed($userId, $start, $end, $included, $chargedStored, MicroEuro::toDecimal($creditUsed), $now);

            return;
        }
        $this->periods->close($userId, $start, $chargedStored, MicroEuro::toDecimal($creditUsed));
    }
}
