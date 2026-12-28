<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\User;
use App\Service\File\FileReadingLimit;
use App\Service\Project\ProjectException;
use App\Service\RateLimitService;

/**
 * The check before a file of a project is read: the account's limit for
 * reading files, then its cost budget. The limit comes first because it can
 * be used up for good, which nobody should learn after paying for budget.
 */
final class FileReadingAdmission
{
    /**
     * @throws ProjectException 429 with the reason
     */
    public static function admit(RateLimitService $rates, User $user): void
    {
        self::limit($rates, $user);
        self::budget($rates, $user);
    }

    /**
     * @throws ProjectException 429 when the limit is used up
     */
    public static function limit(RateLimitService $rates, User $user): void
    {
        $refusal = FileReadingLimit::refusal($rates, $user);
        if (null !== $refusal) {
            throw ProjectException::rateLimited($refusal['resetAt'] ?? null);
        }
    }

    /**
     * @throws ProjectException 429 when the cost budget is used up
     */
    public static function budget(RateLimitService $rates, User $user): void
    {
        if (!$rates->checkCostBudget($user)['allowed']) {
            throw ProjectException::budgetUsedUp();
        }
    }
}
