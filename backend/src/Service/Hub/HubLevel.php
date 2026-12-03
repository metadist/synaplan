<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Service\Tool\SideEffect;

/**
 * How much of one service a person shares through the hub.
 *
 * Read reaches only the tools the service declares read-only; a tool without
 * hints counts as destructive ({@see SideEffect::fromHints()}) and is never a
 * read here.
 */
enum HubLevel: string
{
    case Off = 'off';
    case Read = 'read';
    case All = 'all';

    public function reaches(SideEffect $class): bool
    {
        return match ($this) {
            self::Off => false,
            self::Read => SideEffect::Read === $class,
            self::All => true,
        };
    }
}
