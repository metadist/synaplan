<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Entity\User;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\RateLimitService;

/**
 * Whether a person may ask for one more answer. Asked when their message
 * comes in, and again when a message that waited gets its turn.
 */
final readonly class TurnLimits
{
    public function __construct(
        private RateLimitService $rateLimitService,
        private PremiumFeatureGate $premiumFeatureGate,
    ) {
    }

    /**
     * The message limit, then — when spend is capped — the cost budget.
     * `phone_verified` must reflect phone verification, not email: the limit
     * dialog offers "Verify phone" to anonymous users (#839).
     *
     * @return array<string, mixed>|null the event that reports the limit, null when there is none in the way
     */
    public function errorFor(User $user): ?array
    {
        $rateLimitCheck = $this->rateLimitService->checkLimit($user, 'MESSAGES');
        if (!$rateLimitCheck['allowed']) {
            return [
                'status' => 'error',
                'error' => 'Rate limit exceeded',
                'limit_type' => $rateLimitCheck['limit_type'] ?? 'lifetime',
                'action_type' => 'MESSAGES',
                'limit' => $rateLimitCheck['limit'],
                'used' => $rateLimitCheck['used'],
                'remaining' => $rateLimitCheck['remaining'],
                'reset_at' => $rateLimitCheck['reset_at'] ?? null,
                'user_level' => $user->getUserLevel(),
                'phone_verified' => $user->hasVerifiedPhone(),
            ];
        }

        if (!$this->premiumFeatureGate->isCostBudgetEnforced()) {
            return null;
        }

        $budgetCheck = $this->rateLimitService->checkCostBudget($user);
        if ($budgetCheck['allowed']) {
            return null;
        }

        return [
            'status' => 'error',
            'error' => 'Cost budget exceeded',
            // Machine-readable, so the client never matches the translated text.
            'code' => 'COST_BUDGET_EXCEEDED',
            'limit_type' => 'monthly',
            'action_type' => 'MESSAGES',
            'limit' => $budgetCheck['budget'],
            'used' => $budgetCheck['used_cost'],
            'remaining' => $budgetCheck['remaining'],
            'topup_available' => true,
            'user_level' => $user->getUserLevel(),
            'phone_verified' => $user->hasVerifiedPhone(),
        ];
    }
}
