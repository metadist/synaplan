<?php

declare(strict_types=1);

namespace App\Service\Tool\Loop;

use App\Entity\User;
use App\Service\RateLimitService;

/**
 * Ends a paid tool loop between rounds when nobody is waiting for it or the
 * account can no longer pay for it.
 *
 * The admission check runs once before the loop; without this guard a run
 * that starts with budget left keeps calling the model up to the iteration
 * cap after the budget is gone, or after the client has hung up. The rounds
 * already taken are still charged by the caller.
 *
 * PHP notices a closed connection only when it writes to it, so the
 * disconnect check works on streaming responses, which write as they go.
 */
final readonly class SpendGuard implements ToolLoopGuard
{
    /**
     * What the person reads when the budget ended a run between rounds.
     */
    public const BUDGET_NOTE = 'Stopped before the next tool round: the monthly usage budget of this account is used up.';

    private \Closure $clientGone;

    /**
     * @param (\Closure(): bool)|null $clientGone defaults to PHP's connection_aborted()
     */
    public function __construct(
        private RateLimitService $rateLimits,
        private User $user,
        ?\Closure $clientGone = null,
    ) {
        $this->clientGone = $clientGone ?? static fn (): bool => 1 === connection_aborted();
    }

    public function stopBefore(int $iteration): ?ToolLoopStop
    {
        if (($this->clientGone)()) {
            return ToolLoopStop::Disconnected;
        }
        if (!$this->rateLimits->checkCostBudget($this->user)['allowed']) {
            return ToolLoopStop::Budget;
        }

        return null;
    }
}
