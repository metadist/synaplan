<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Tool\Execution\ToolLimits;

/**
 * How many characters the text of one web tool result (a search with its
 * passages, a page) may take in a run. No fixed size: the answering model's
 * window and what is left of the payer's monthly budget decide (owner, no
 * fixed caps).
 *
 * The room is the smallest of three amounts, never below
 * {@see ToolLimits::RESULT_CHARS}:
 *
 * - a share of the window ({@see WINDOW_PERCENT}), so one result leaves
 *   space for the conversation, the other results of the run and the answer;
 * - what is still free below the share of the window at which the run folds
 *   its older steps into notes ({@see ChatRunLoopLimits::compactAtPercent()}),
 *   so several results of one step do not overflow the window: each one is
 *   sized against the transcript as it is after the results before it;
 * - a share of what is left of the monthly budget ({@see BUDGET_PERCENT}),
 *   counted at the model's input price, so a nearly used budget gets the
 *   standard room again. A result that takes the call past the model's
 *   long-context limit is counted at the rate above it
 *   ({@see ChatRunRates::charsFor()}).
 *
 * Unknown window: the standard room. The shares are named constants and not
 * settings: the operator's levers are the model (its window) and the
 * monthly budget; the shares only keep a result in step with the run's
 * folding of the transcript.
 */
final class WebTextRoom
{
    /** One web result may take this share of the model's window. */
    public const WINDOW_PERCENT = 10;

    /** One web result may cost this share of what is left of the monthly budget, for each call that sends it. */
    public const BUDGET_PERCENT = 2;

    private const CHARS_PER_TOKEN = 4;

    /**
     * @param int|null              $windowTokens  the model's context window; null when the catalog has none
     * @param int                   $promptChars   what the next call sends so far: the base prompt and the transcript
     * @param int                   $foldAtPercent the share of the window at which the run folds older steps
     * @param ChatRunRates|null     $rates         the model's price; null when it has none
     * @param ChatRunAllowance|null $allowance     what the payer may still spend; null when not read
     */
    public static function chars(?int $windowTokens, int $promptChars, int $foldAtPercent, ?ChatRunRates $rates, ?ChatRunAllowance $allowance): int
    {
        if (null === $windowTokens || $windowTokens <= 0) {
            return ToolLimits::RESULT_CHARS;
        }
        if (null !== $allowance && !$allowance->allowed) {
            return ToolLimits::RESULT_CHARS;
        }
        $windowChars = $windowTokens * self::CHARS_PER_TOKEN;
        $room = min(
            intdiv($windowChars * self::WINDOW_PERCENT, 100),
            intdiv($windowChars * max(0, $foldAtPercent), 100) - max(0, $promptChars),
        );
        $budget = self::budgetChars($rates, $allowance, $promptChars);
        if (null !== $budget) {
            $room = min($room, $budget);
        }

        return max(ToolLimits::RESULT_CHARS, $room);
    }

    /** Characters the budget share pays for at the model's input price; null without a price or a monthly budget. */
    private static function budgetChars(?ChatRunRates $rates, ?ChatRunAllowance $allowance, int $promptChars): ?int
    {
        $left = null === $allowance ? null : $allowance->leftMicro;
        if (null === $rates || null === $left) {
            return null;
        }

        return $rates->charsFor(max(0, $left) * self::BUDGET_PERCENT / 100, $promptChars);
    }
}
