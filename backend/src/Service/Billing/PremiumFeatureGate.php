<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\User;
use App\Exception\ApiKeyPlanRequiredException;
use App\Model\AccountLevel;
use App\Repository\ConfigRepository;
use App\Security\AccountAccess;
use App\Service\RateLimitService;
use App\Service\Usage\StorageQuotaService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Single decision point for "is this paid-tier feature available to the user?".
 *
 * Mirrors what {@see RateLimitService::checkLimit()} and
 * {@see StorageQuotaService::getStorageLimit()} already do: when no Stripe
 * configuration is present the install runs in open-source mode and every tier
 * gate opens. Without this, an install that never sells a subscription would
 * still block its own `NEW` users out of features, because the tier checks were
 * written for the hosted SaaS.
 *
 * That behaviour also has to hold for distribution channels: the AWS
 * Marketplace policies forbid a listed product from restricting functionality
 * by number of users, so the shipped default (no Stripe keys) must be
 * unrestricted.
 */
final readonly class PremiumFeatureGate
{
    /** The levels that own the paid feature set once billing is configured: every paid level, and ADMIN. */
    public const PAID_LEVELS = AccountLevel::ABOVE_NEW;

    public const CONFIG_GROUP = 'SYSTEM_FLAGS';

    public const CONFIG_KEY = 'COST_BUDGET_GATE_ENABLED';

    public function __construct(
        private BillingService $billingService,
        #[Autowire(env: 'default::bool:COST_BUDGET_GATE_ENABLED')]
        private bool $costBudgetGateEnabled = false,
        private ?RequestStack $requestStack = null,
        private ?ConfigRepository $configRepository = null,
    ) {
    }

    public function isUnlockedFor(User $user): bool
    {
        return $this->isUnlockedForLevel($user->getRateLimitLevel());
    }

    public function isUnlockedForLevel(string $level): bool
    {
        if (!$this->billingService->isEnabled()) {
            return true;
        }

        return $this->isPaidLevel($level);
    }

    public function isPaidLevel(string $level): bool
    {
        return \in_array(strtoupper($level), self::PAID_LEVELS, true);
    }

    /**
     * API keys are a paid-plan feature once this install sells a subscription.
     * An install without billing keeps keys open for every account.
     */
    public function assertApiKeysAllowed(User $user): void
    {
        if (null !== AccountAccess::credential($user) || !$this->isUnlockedFor($user)) {
            throw new ApiKeyPlanRequiredException();
        }
        if (!$user->isEmailVerified()) {
            throw ApiKeyPlanRequiredException::addressUnverified();
        }
        $generation = $user->getMailboxGeneration();
        $request = $this->requestStack?->getCurrentRequest();
        if (null === $request || $generation < 1) {
            return;
        }
        $tokenUser = $request->attributes->get('access_token_user_id');
        $tokenUserId = is_int($tokenUser) || (is_string($tokenUser) && ctype_digit($tokenUser)) ? (int) $tokenUser : null;
        // Only the token's own account. An administrator provisioning a key
        // for someone else carries the administrator's generation, which says
        // nothing about the target.
        if (null === $tokenUserId || $tokenUserId !== (int) $user->getId()) {
            return;
        }
        $carried = $request->attributes->get('access_token_mbg');
        $carriedGen = is_int($carried) || (is_string($carried) && ctype_digit($carried)) ? (int) $carried : 0;
        if ($carriedGen < $generation) {
            throw ApiKeyPlanRequiredException::sessionEnded();
        }
    }

    /**
     * The cost budget is denominated in the plan a user pays for, so enforcing
     * it without billing would charge an install against a budget nobody sold.
     *
     * A saved admin row wins over the environment variable, so the switch can
     * be changed in Configuration without a restart. With no row, the
     * environment variable still decides.
     */
    public function isCostBudgetEnforced(): bool
    {
        return $this->costBudgetGateOn() && $this->billingService->isEnabled();
    }

    private function costBudgetGateOn(): bool
    {
        $stored = $this->configRepository?->getValue(0, self::CONFIG_GROUP, self::CONFIG_KEY);
        if (null === $stored || '' === trim($stored)) {
            return $this->costBudgetGateEnabled;
        }

        return filter_var($stored, \FILTER_VALIDATE_BOOL);
    }
}
