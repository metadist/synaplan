<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Model slots the admin sets for the whole instance. A member's own row
 * for one of them is no longer read (§0 #20): the chat model runs the
 * turn, and the planner, source reader and fact-checker are instance
 * settings on Admin → Research and Admin → AI Models. Rows saved before
 * stay in BCONFIG and are ignored.
 */
final class InstanceModelSlots
{
    public const PLAN = 'PLAN';
    public const READ = 'READ';
    public const VERIFY = 'VERIFY';

    private const SLOTS = [self::PLAN, self::READ, self::VERIFY];

    public static function covers(string $setting): bool
    {
        return \in_array(strtoupper($setting), self::SLOTS, true);
    }
}
