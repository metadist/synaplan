<?php

declare(strict_types=1);

namespace App\Service\Project;

/**
 * Who the projects switch turns the feature on for. Each position holds
 * the accounts of the position before it: an administrator has every paid
 * feature, and everyone includes the paid plans.
 */
enum ProjectsAudience
{
    case Off;

    /** Accounts with the admin level only; everyone else gets what Off gives. */
    case Admins;

    /**
     * Accounts on a paid plan, and administrators. While Stripe billing is
     * not set up (no secret key, or no price in any slot) every paid
     * feature is open, so there it is everyone
     * ({@see \App\Service\Billing\PremiumFeatureGate}).
     */
    case Paid;

    case Everyone;

    /**
     * The position that reaches fewer accounts: this one or the other.
     */
    public function narrowerOf(self $other): self
    {
        return $this->reach() <= $other->reach() ? $this : $other;
    }

    private function reach(): int
    {
        return match ($this) {
            self::Off => 0,
            self::Admins => 1,
            self::Paid => 2,
            self::Everyone => 3,
        };
    }
}
