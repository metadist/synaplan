<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\User;

/**
 * The billing month of an account: the span one included budget covers.
 *
 * An account with a subscription starts its month on the day of the month
 * the subscription began (`subscription.subscription_start` in
 * BPAYMENTDETAILS). An account without one uses the calendar month. A month
 * with fewer days than the anchor day starts on its last day.
 *
 * The one copy of this rule. {@see CostBudgetCalculator} reads the running
 * month with it, and {@see CreditLedger} walks the ended months with it, so
 * a closed month is the same span the budget was checked against.
 */
final readonly class BillingMonth
{
    /**
     * The billing month that contains $at (Unix seconds): its first and its
     * last second. Two months that follow each other have no gap: the next
     * one starts one second after this one ends.
     *
     * @return array{0: int, 1: int}
     */
    public function containing(User $user, int $at): array
    {
        $year = (int) date('Y', $at);
        $month = (int) date('n', $at);
        $day = (int) date('j', $at);

        $subscriptionStart = $user->getSubscriptionData()['subscription_start'] ?? null;
        if (!$subscriptionStart || !is_numeric($subscriptionStart)) {
            return [
                (int) mktime(0, 0, 0, $month, 1, $year),
                (int) mktime(23, 59, 59, $month, (int) date('t', $at), $year),
            ];
        }

        $anchorDay = (int) date('j', (int) $subscriptionStart);
        $effectiveAnchor = min($anchorDay, (int) date('t', $at));

        // On or after the anchor day the month began in this calendar month
        // and ends the day before the anchor day of the next one.
        if ($day >= $effectiveAnchor) {
            [$nextMonth, $nextYear] = 12 === $month ? [1, $year + 1] : [$month + 1, $year];
            $daysInNextMonth = (int) date('t', (int) mktime(0, 0, 0, $nextMonth, 1, $nextYear));

            return [
                (int) mktime(0, 0, 0, $month, $effectiveAnchor, $year),
                (int) mktime(23, 59, 59, $nextMonth, min($anchorDay, $daysInNextMonth) - 1, $nextYear),
            ];
        }

        // Before the anchor day the month began in the calendar month before.
        [$previousMonth, $previousYear] = 1 === $month ? [12, $year - 1] : [$month - 1, $year];
        $daysInPreviousMonth = (int) date('t', (int) mktime(0, 0, 0, $previousMonth, 1, $previousYear));

        return [
            (int) mktime(0, 0, 0, $previousMonth, min($anchorDay, $daysInPreviousMonth), $previousYear),
            (int) mktime(23, 59, 59, $month, $effectiveAnchor - 1, $year),
        ];
    }
}
