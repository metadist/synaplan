<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * The one fresh start a run gives itself before it gives up: after it went
 * in circles a second time, or kept answering without working on its open
 * plan. The model is told what went wrong and the counters start again. A
 * run does this once; the next time it ends, and the person decides.
 *
 * It stays the same run, so the cost limit of the answer still counts all of
 * it: a fresh start never buys a second budget.
 */
final class ChatRunSecondTry
{
    public const CIRCLING = 'You were still going in circles, so this is a fresh start. '
        .'Do not repeat a call you already made: take a clearly different approach, or answer from what you already have.';

    public const NO_PROGRESS = 'You answered several times without using a tool while plan items are still open. This is a fresh start: '
        .'use a tool for the next open item, or mark the items done with update_plan and write the final answer.';

    public static function left(ChatRunState $state): bool
    {
        return !$state->retried;
    }

    public static function begin(ChatRunState $state, ChatRunEnd $why, ChatRunEvents $events): void
    {
        $state->retried = true;
        $state->nudges = 0;
        // Already told once: the next signal ends the run.
        $state->stall = [...ChatRunStallDetector::EMPTY, 'seen' => $state->stall['seen'], 'nudged' => true];
        $state->messages[] = ['role' => 'user', 'content' => ChatRunEnd::Circling === $why ? self::CIRCLING : self::NO_PROGRESS];
        $events->append($state->runId, ChatRunEvents::CIRCLING, ['retry' => true, 'reason' => $why->value]);
    }
}
