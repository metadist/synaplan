<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * Who the loop switch turns the agent loop on for.
 */
enum ChatLoopAudience
{
    case Off;
    /** Accounts with the admin level only; everyone else gets what Off gives. */
    case Admins;
    case Everyone;
}
