<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

/** The web search the answer of a run was written from. Its marks, `[2]`, count the pages of that search. */
final class RunWebSearch
{
    /**
     * A search step of the plan comes first: it may have asked for something
     * else than the search before the plan, and the answer was written after it.
     *
     * @param array<string, mixed> $metadata   of the answer, with what a step of the plan found
     * @param mixed                $beforePlan what was found before the plan
     *
     * @return array<string, mixed>|null null when the run found nothing on the web
     */
    public static function found(array $metadata, mixed $beforePlan = null): ?array
    {
        foreach ([$metadata['search_results'] ?? null, $beforePlan] as $found) {
            if (is_array($found) && is_array($found['results'] ?? null) && [] !== $found['results']) {
                return $found;
            }
        }

        return null;
    }
}
