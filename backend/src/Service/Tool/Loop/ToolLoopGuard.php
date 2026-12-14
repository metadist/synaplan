<?php

declare(strict_types=1);

namespace App\Service\Tool\Loop;

/**
 * Asked by {@see AgentToolLoop} before every round after the first, so a run
 * can end between rounds for a reason outside the model's answer.
 */
interface ToolLoopGuard
{
    /**
     * @param int $iteration the number of rounds already taken
     *
     * @return ToolLoopStop|null a limit stop ends the run; null takes the round
     */
    public function stopBefore(int $iteration): ?ToolLoopStop;
}
