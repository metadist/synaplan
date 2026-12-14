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
 * A caller that writes its usage row only after the whole run passes the
 * provider cost of the rounds taken so far as `$unbilledCost`, so the run's
 * own spend counts before it reaches the usage log. A run on the person's
 * own provider key does not spend the Synaplan budget and passes
 * `$budgetApplies = false`.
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
     * @param (\Closure(): bool)|null  $clientGone   defaults to PHP's connection_aborted()
     * @param (\Closure(): float)|null $unbilledCost raw provider cost of the rounds taken and not yet in the usage log
     */
    public function __construct(
        private RateLimitService $rateLimits,
        private User $user,
        ?\Closure $clientGone = null,
        private ?\Closure $unbilledCost = null,
        private bool $budgetApplies = true,
    ) {
        $this->clientGone = $clientGone ?? static fn (): bool => 1 === connection_aborted();
    }

    public function stopBefore(int $iteration): ?ToolLoopStop
    {
        if (($this->clientGone)()) {
            return ToolLoopStop::Disconnected;
        }
        if (!$this->budgetApplies) {
            return null;
        }

        $budget = $this->rateLimits->checkCostBudget($this->user);
        if (!$budget['allowed']) {
            return ToolLoopStop::Budget;
        }

        return $this->unbilledExceeds($budget) ? ToolLoopStop::Budget : null;
    }

    /**
     * @param array<string, mixed> $budget {@see RateLimitService::checkCostBudget()}
     */
    private function unbilledExceeds(array $budget): bool
    {
        // A plan without a monthly budget has nothing to run out of.
        if (null === $this->unbilledCost || (float) ($budget['budget'] ?? 0) <= 0) {
            return false;
        }
        $unbilled = ($this->unbilledCost)();
        if ($unbilled <= 0) {
            return false;
        }
        $charged = $unbilled * (1.0 + (float) ($budget['markup_percent'] ?? 0) / 100.0);

        return $charged >= (float) ($budget['remaining'] ?? 0);
    }
}
