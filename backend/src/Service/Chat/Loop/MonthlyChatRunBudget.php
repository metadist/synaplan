<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\User;
use App\Service\RateLimitService;

/**
 * The payer's monthly cost budget, read fresh before each call. It is the
 * only amount that ends a run (§0 #170): a plan without a monthly budget
 * has no cost limit at all.
 */
final readonly class MonthlyChatRunBudget implements ChatRunBudget
{
    private const MICRO = 1_000_000;

    public function __construct(private RateLimitService $rateLimits)
    {
    }

    public function allowance(User $payer): ChatRunAllowance
    {
        $budget = $this->rateLimits->checkCostBudget($payer);
        if ((float) $budget['budget'] <= 0) {
            return new ChatRunAllowance(true, null);
        }

        return new ChatRunAllowance($budget['allowed'], max(0, (int) round((float) $budget['remaining'] * self::MICRO)));
    }
}
