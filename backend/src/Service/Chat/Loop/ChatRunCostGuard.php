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
 * past the limit only when a call costs more than its estimate. A budget
 * already used up (another chat spent it meanwhile) pays for nothing more:
 * the run ends at once.
 *
 * Below 80 % the model hears nothing about cost. It takes a note behind the
 * tool results for the person's words, and answers about the budget instead
 * of the question.
 *
 * A model without a price costs nothing here; circle detection ends a
 * stuck run of such a model (owner decision: no token limit).
 */
final readonly class ChatRunCostGuard
{
    /** Said once, when spent, the next working call and the reserve pass {@see SOFT_PERCENT} of the limit. */
    public const NEARLY_USED = 'The monthly budget of this person is nearly used up. Finish up now: work with what you already have and write the answer. '
        .'When that leaves something undone that the person asked for, name it and say in one short sentence, in the language of your answer, that you stopped there because the monthly budget is nearly used up. Give no other reason for it.';

    /** The same in a chat several people write in: all of them read the answer, and the budget is a matter of the person who asked. */
    public const NEARLY_USED_SHARED = 'A usage limit is nearly reached. Finish up now: work with what you already have and write the answer. '
        .'When that leaves something undone that the person asked for, name it and say in one short sentence, in the language of your answer, that you stopped there because of a usage limit. Give no other reason for it.';

    private const SOFT_PERCENT = 80;

    public function __construct(
        private ChatRunBudget $budget,
        private ChatRunLoopLimits $limits,
    ) {
    }

    /** Asked before a working call; the wrap-up call is the reserve and is not checked again. */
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
        $planned = $state->costMicro + ChatRunCostEstimate::next($state) + $reserve;
        if ($planned >= $limit) {
            return new ChatRunCostCheck(ChatRunEnd::PayerEmpty);
        }

        return new ChatRunCostCheck(null, $planned * 100 >= $limit * self::SOFT_PERCENT);
    }

    public static function note(bool $shared): string
    {
        return $shared ? self::NEARLY_USED_SHARED : self::NEARLY_USED;
    }

    /**
     * The transcript without {@see self::note()}, for a call the note is not meant for.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<array<string, mixed>>
     */
    public static function withoutNote(array $messages): array
    {
        return array_values(array_filter($messages, static fn (array $message): bool => !\in_array($message['content'] ?? null, [self::NEARLY_USED, self::NEARLY_USED_SHARED], true)));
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
}
