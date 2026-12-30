<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Prompt\ChatPromptBlocks;

/**
 * What the turn found on the web before its plan started, for a step that
 * answers.
 *
 * A plan with a `web_search` step hands the results over itself. The single
 * chat step of an agent's schedule has none: the search ran, its results were
 * stored as the sources of the answer, and the model never saw them. Asked
 * for the news of today, it made some up.
 */
final class FoundOnTheWeb
{
    private const ANSWERING = [Capability::Chat, Capability::RagQuery];

    /** The block for the system prompt, or '' when nothing was looked up or a step of the plan hands it over. */
    public static function forStep(TaskNode $node, NodeContext $context): string
    {
        if (!in_array($node->capability, self::ANSWERING, true)
            || in_array(Capability::WebSearch->value, $context->planCapabilities, true)) {
            return '';
        }
        $results = $context->options['search_results'] ?? null;

        return is_array($results) ? ChatPromptBlocks::webSearchResults($results) : '';
    }
}
