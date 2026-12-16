<?php

declare(strict_types=1);

namespace App\Service\Multitask;

/**
 * Tells the planner which message to plan.
 *
 * The thread before the current message is replayed as plain turns, and the
 * current one starts with the turn context block. Without this rule a model
 * can take the earlier question for the request and plan it a second time.
 * A message that continues an earlier request (the time the assistant asked
 * for, a yes, "again") still plans that request.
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
            Plan the last user message. It is a JSON object; BTEXT is what the person wrote. The messages before it are context and already answered: do not plan them again, unless the last message continues one of them (it answers a question the assistant asked, says yes to an offer, or asks to repeat or change it). Then plan that request with the new detail. Earlier messages also show what the last one refers to ("that file", "the second one"). A file that an earlier folder read listed is read from the same `params.channel` and `params.folder`, with its name as `params.pattern`.


            RULE;
    }
}
