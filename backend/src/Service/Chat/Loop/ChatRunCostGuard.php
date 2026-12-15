<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\User;

/**
 * The cost limit of a run (03 §1.3), read fresh before every model call.
 *
 * The only amount that ends a run is the payer's monthly budget (§0 #170):
 * the run may spend what is left of it now. It holds back a reserve for
 * the wrap-up call: the estimated cost of that call
 * ({@see ChatRunCostEstimate}), at least a tenth of what the run may spend.
 * A plan without a monthly budget has no cost limit; circle detection and
 * Stop still end a stuck run.
 *
 * A working call is made only when it leaves the reserve: spent, the next
 * working call ({@see ChatRunCostEstimate::next()}) and the reserve stay
 * under the limit. Past 80 % of that the model is told once to finish up;
 * at the limit the run wraps up instead of making the working call. It goes
 * past the limit only when a call costs more than its estimate. A budget already used
 * up (another chat spent it meanwhile) pays for nothing more: the run ends
 * at once.
 *
 * A model without a price costs nothing here; circle detection ends a
 * stuck run of such a model (owner decision: no token limit).
 */
final readonly class ChatRunCostGuard
{
    /** Said once, when spent plus reserve pass {@see SOFT_PERCENT} of the limit. */
    public const NEARLY_USED = 'The monthly budget of this person is nearly used up. Finish up now: work with what you already have and write the answer.';

    private const SOFT_PERCENT = 80;

    public function __construct(
        private ChatRunBudget $budget,
        private ChatRunLoopLimits $limits,
    ) {
    }

    public function check(ChatRunState $state, User $payer): ChatRunCostCheck
    {
        $allowance = $this->budget->allowance($payer);
        if (!$allowance->allowed) {
            return new ChatRunCostCheck(ChatRunEnd::BudgetUsed);
        }
        $room = self::room($allowance);
        if (null === $room) {
            return new ChatRunCostCheck(null);
        }
        $limit = $state->costMicro + $room;
        $reserve = $this->reserve(ChatRunCostEstimate::wrapUp($state), $limit);
        // The wrap-up call itself only needs its reserve.
        $next = ChatRunState::MODE_WRAP_UP === $state->mode ? 0 : ChatRunCostEstimate::next($state);
        $planned = $state->costMicro + $next + $reserve;
        if ($planned >= $limit) {
            return new ChatRunCostCheck(ChatRunEnd::PayerEmpty, $limit, true);
        }

        return new ChatRunCostCheck(null, $limit, $planned * 100 >= $limit * self::SOFT_PERCENT);
    }

    /** The reserve for the wrap-up: its estimate, at least the configured share of the limit. */
    public function reserve(int $wrapUpMicro, int $limitMicro): int
    {
        return max($wrapUpMicro, intdiv(max(0, $limitMicro) * $this->limits->reservePercent(), 100));
    }

    /** What the run may still spend: what the payer has left this month; null without a monthly budget. */
    public static function room(ChatRunAllowance $allowance): ?int
    {
        return null === $allowance->leftMicro ? null : max(0, $allowance->leftMicro);
    }

    /** The line the model gets with each working call while a limit applies. */
    public static function line(int $spentMicro, int $limitMicro): string
    {
        return 'Monthly budget for this answer: '.self::dollars($limitMicro).', used '.self::dollars($spentMicro)
            .' ('.self::dollars(max(0, $limitMicro - $spentMicro)).' left). Plan your remaining steps to finish within it.';
    }

    private static function dollars(int $micro): string
    {
        return '$'.number_format($micro / 1_000_000, $micro > 0 && $micro < 10_000 ? 4 : 2, '.', '');
    }
}
