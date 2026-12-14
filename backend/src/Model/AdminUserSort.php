<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Order of Admin → People → Users (`GET /api/v1/admin/users?sort=`).
 */
enum AdminUserSort: string
{
    /** The case values, for the OpenAPI enum. */
    public const VALUES = ['newest', 'lastActive', 'inactive'];

    /** Newest account first. */
    case Newest = 'newest';

    /** Most recently active first; accounts that were never active come last. */
    case LastActive = 'lastActive';

    /** Accounts that were never active first, then the longest inactive. */
    case Inactive = 'inactive';

    /** An unknown or missing value is the default order. */
    public static function fromQuery(mixed $value): self
    {
        return \is_string($value) ? self::tryFrom($value) ?? self::Newest : self::Newest;
    }
}
