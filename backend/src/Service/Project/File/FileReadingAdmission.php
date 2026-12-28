<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\User;
use App\Service\Project\ProjectException;
use App\Service\RateLimitService;

/**
 * The check before a file of a project is read: the account's limit for
 * reading files, then its cost budget. The limit comes first because it can
 * be used up for good, which nobody should learn after paying for budget.
 */
final class FileReadingAdmission
{
    private const ACTION = 'FILE_ANALYSIS';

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
        $check = $rates->checkLimit($user, self::ACTION);
        if (!($check['allowed'] ?? false)) {
            throw ProjectException::rateLimited(self::resetAt($check));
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

    /**
     * When a used-up limit lets the next file through, as Unix time. Null for
     * one that never does by itself: only a larger plan helps.
     */
    public static function freeAgainAt(RateLimitService $rates, User $user): ?int
    {
        return self::resetAt($rates->checkLimit($user, self::ACTION));
    }

    /**
     * @param array<string, mixed> $check
     */
    private static function resetAt(array $check): ?int
    {
        return \is_int($check['reset_at'] ?? null) ? $check['reset_at'] : null;
    }
}
