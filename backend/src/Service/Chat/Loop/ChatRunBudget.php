<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\User;

/**
 * What the payer may pay for. Asked before every call of a run, not only
 * before the turn.
 */
interface ChatRunBudget
{
    /** Whether the payer may still pay, and what is left of the monthly budget, read fresh. */
    public function allowance(User $payer): ChatRunAllowance;
}
