<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Recovery;

use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Tool\Source\SkillToolSource;

/**
 * Whether a write step uses a node's result, directly or through steps in
 * between. A recovery that changes what a read finds must not run then: the
 * write would change a different page, ticket or file than the one asked for.
 */
final class WriteDependency
{
    public static function feedsWrite(TaskPlan $plan, string $nodeId): bool
    {
        $sources = [$nodeId => true];
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($plan->nodes as $candidate) {
                if (isset($sources[$candidate->id]) || [] === array_intersect($candidate->dependsOn, array_keys($sources))) {
                    continue;
                }
                if (in_array($candidate->capability->value, SkillToolSource::WRITE_CAPABILITIES, true)) {
                    return true;
                }
                $sources[$candidate->id] = true;
                $changed = true;
            }
        }

        return false;
    }
}
