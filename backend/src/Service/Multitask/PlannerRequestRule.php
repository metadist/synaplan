<?php

declare(strict_types=1);

namespace App\Service\Multitask;

/**
 * Tells the planner which message to plan.
 *
 * The thread before the current message is replayed as plain turns, and the
 * current one starts with the turn context block. Without this rule a model
 * can take the earlier question for the request and plan it a second time.
 */
final class PlannerRequestRule
{
    private function __construct()
    {
    }

    public static function forSystemPrompt(): string
    {
        return <<<'RULE'
            ## Which message to plan
            Plan only the last user message. It is a JSON object; BTEXT is what the person wrote. The messages before it are already answered: never plan them again. Use them only to see what the request refers to ("that file", "the second one") and where that is: a file listed earlier is read from the same `params.channel` and `params.folder`, with its name as `params.pattern`.


            RULE;
    }
}
