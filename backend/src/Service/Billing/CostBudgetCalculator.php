<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\User;
use App\Model\ReloadStatus;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Repository\UseLogRepository;
use App\Service\Billing\Reload\ReloadSettings;
use Psr\Clock\ClockInterface;

/**
 * Works out the cost budget of an account for its running billing month.
 *
 * Budget = the included budget of the level (BSUBSCRIPTIONS) + the reload
 * credit ({@see CreditLedger}) + the one-time top-ups bought in this month
 * (BTOPUPS). Used = the provider cost in BUSELOG for the month plus the
 * operator's markup. The budget is read whether or not Stripe is
 * configured: it belongs to the level, not to the payment.
 *
 * The month is the billing month of {@see BillingMonth}, except that it
 * starts after the last month the ledger closed when that month ends later:
 * after the billing day moved, a closed month keeps its own end.
 *
 * An included budget of 0 means no limit. That is decided on the included
 * budget alone: a credit or a top-up never turns an unlimited account into
 * a limited one, and such an account has no reload.
 *
 * The one caller is {@see \App\Service\RateLimitService::checkCostBudget()},
 * which every paid call goes through. The shape of the result is pinned by
 * `CostBudgetCallersUnchangedTest` and documented as
 * {@see \App\DTO\CostBudgetStatus}.
 */
final readonly class CostBudgetCalculator
{
    public function __construct(
        private SubscriptionRepository $subscriptions,
        private TopupRepository $topups,
        private UseLogRepository $useLog,
        private CreditLedger $ledger,
        private BillingMonth $billingMonth,
        private ReloadSettings $reloadSettings,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The first and the last second of the billing month $user is in now.
     *
     * @return array{0: int, 1: int}
     */
    public function billingMonth(User $user): array
    {
        return $this->billingMonth->containing($user, $this->clock->now()->getTimestamp());
    }

    /**
     * The budget of $user now. Money is euros as a string with two
     * decimals; `used_cost` includes the markup, `raw_cost` does not.
     * `budget` and `remaining` are `0.00` when the account has no limit, so
     * a reader that acts on `remaining` checks `reload` or `included_budget`
     * first. `reload` is null for an account without a limit.
     *
     * @param float $markupPercent what the operator adds to the provider cost, in percent
     *
     * @return array{allowed: bool, used_cost: string, raw_cost: string, markup_percent: float, base_budget: string, topups: string, budget: string, remaining: string, percent: float, period_start: int, period_end: int, included_budget: string, credit_balance: string, reload: array{amount_eur: int|null, auto: bool, state: string}|null}
     */
    public function status(User $user, float $markupPercent): array
    {
        $userId = (int) $user->getId();
        $now = $this->clock->now()->getTimestamp();
        [$periodStart, $periodEnd] = $this->billingMonth->containing($user, $now);

        $subscription = $this->subscriptions->findOneBy(['level' => $user->getRateLimitLevel()]);
        $included = $subscription ? (float) $subscription->getCostBudgetMonthly() : 0.0;
        $includedText = number_format($included, 2, '.', '');

        $standing = $this->ledger->standing($user, $now, $includedText, $markupPercent);
        $credit = MicroEuro::toFloat($standing->balance);
        // A month the ledger closed keeps its own span when the billing day
        // moved since, so the running month starts after it: no usage counts
        // in a closed month and in this one.
        if (null !== $standing->closedUntil && $standing->closedUntil >= $periodStart) {
            $periodStart = $standing->closedUntil + 1;
        }

        // What the account may spend on top of the included budget: the
        // top-ups of this month, and the credit that is left of its reloads.
        $topups = $this->topups->sumForUserInPeriod($userId, $periodStart, $periodEnd);

        // What the account is billed for this month: the provider cost plus the markup.
        $rawCost = $this->useLog->getTotalCostByUser($userId, $periodStart, $periodEnd);
        $chargedCost = $rawCost * (1.0 + ($markupPercent / 100.0));

        $base = [
            'used_cost' => number_format($chargedCost, 2, '.', ''),
            'raw_cost' => number_format($rawCost, 2, '.', ''),
            'markup_percent' => round($markupPercent, 2),
            'base_budget' => $includedText,
            'topups' => number_format($topups, 2, '.', ''),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'included_budget' => $includedText,
            'credit_balance' => number_format($credit, 2, '.', ''),
        ];

        // No included budget: no limit, whatever was topped up or reloaded.
        if ($included <= 0) {
            return [
                ...$base,
                'allowed' => true,
                'budget' => '0.00',
                'remaining' => '0.00',
                'percent' => 0.0,
                'reload' => null,
            ];
        }

        $budget = $included + $credit + $topups;
        $choice = $this->reloadSettings->of($user);

        return [
            ...$base,
            'allowed' => $chargedCost < $budget,
            'budget' => number_format($budget, 2, '.', ''),
            'remaining' => number_format(max(0.0, $budget - $chargedCost), 2, '.', ''),
            'percent' => round(max(0.0, min(100.0, ($chargedCost / $budget) * 100)), 1),
            'reload' => [
                'amount_eur' => $choice->amountEur,
                'auto' => $choice->auto,
                'state' => null === $standing->open ? ReloadStatus::NO_RELOAD : $standing->open->value,
            ],
        ];
    }
}
