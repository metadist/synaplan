<?php

declare(strict_types=1);

namespace App\Service\Usage;

use App\Entity\User;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\RateLimitService;

/**
 * The check every paid call makes before it reaches a provider: the action's
 * rate limit, then the account's cost budget. A call that only continues work
 * already admitted checks the budget alone.
 */
final class SpendAdmission
{
    /**
     * @throws RateLimitExceededException when the action's limit is reached
     * @throws BudgetExhaustedException   when the cost budget is used up
     */
    public static function admit(RateLimitService $rateLimits, User $user, string $action): void
    {
        self::limit($rateLimits, $user, $action);
        self::budget($rateLimits, $user);
    }

    /**
     * @throws RateLimitExceededException when the action's limit is reached
     */
    public static function limit(RateLimitService $rateLimits, User $user, string $action): void
    {
        $check = $rateLimits->checkLimit($user, $action);
        if (!($check['allowed'] ?? false)) {
            $resetAt = $check['reset_at'] ?? null;

            throw new RateLimitExceededException($action, (int) ($check['used'] ?? 0), (int) ($check['limit'] ?? 0), null, is_int($resetAt) ? $resetAt : null);
        }
    }

    /**
     * @throws BudgetExhaustedException when the cost budget is used up
     */
    public static function budget(RateLimitService $rateLimits, User $user): void
    {
        if (!$rateLimits->checkCostBudget($user)['allowed']) {
            throw new BudgetExhaustedException();
        }
    }
}
