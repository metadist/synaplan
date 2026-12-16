<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Model slots that are set for the whole instance. A member's own row
 * for one of them is no longer read (§0 #20): the chat model runs the
 * turn. The planner comes with a provider's default bindings or
 * `app:model:set-default`. Rows a member saved before stay in BCONFIG and
 * are ignored. Reading and checking have no slot of their own any more:
 * they run on the model under "Choosing a topic" (§0 #212).
 */
final class InstanceModelSlots
{
    public const PLAN = 'PLAN';

    private const SLOTS = [self::PLAN];

    public static function covers(string $setting): bool
    {
        return \in_array(strtoupper($setting), self::SLOTS, true);
    }
}
