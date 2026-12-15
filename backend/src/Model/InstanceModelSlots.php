<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Model slots that are set for the whole instance. A member's own row
 * for one of them is no longer read (§0 #20): the chat model runs the
 * turn. The source reader and fact-checker are set under Admin → AI
 * infrastructure → Research; the planner comes with a provider's default
 * bindings or `app:model:set-default`. Rows a member saved before stay in
 * BCONFIG and are ignored.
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
