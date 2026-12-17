<?php

declare(strict_types=1);

namespace App\Service\Multitask\Plan;

use App\Service\RAG\ChatKnowledgeContextLoader;

/**
 * Which classified turns may be planned, and when a one-node plan may be
 * handed back to the legacy router.
 *
 * A chat pinned to an assistant (`source = agent`) skips the sorter and stays
 * `intent = chat`. It still has to be planned: otherwise "save this into a
 * text file" is only talked about. The legacy router executes the
 * classification, not the planned node, so that file step stays on the DAG.
 */
final class PlanEligibility
{
    /**
     * @var list<string>
     */
    public const SOURCES = [
        'ai_sorting',
        'attachment_document_or_audio',
        'saved_task',
        'agent',
    ];

    public static function shouldPlan(?string $source): bool
    {
        return in_array($source, self::SOURCES, true);
    }

    /**
     * A one-node plan uses the legacy router when that router would perform
     * the same step, or when planning gave up. A chat classification with a
     * different planned step (a pinned assistant asked to save a file) stays
     * on the DAG.
     *
     * A lone `rag_query` on a chat turn goes to the router as well. The chat
     * searches the user's knowledge itself ({@see routerOptions()}) and also
     * brings the thread and the user's memories, which the graph step does
     * not load: "what is my employer?" right after "remember my employer is
     * …" would otherwise be answered without the memory.
     */
    public static function useLegacyRouter(bool $fallback, Capability $planned, Capability $classified): bool
    {
        if ($planned === $classified || $fallback) {
            return true;
        }
        if (Capability::Chat === $classified && Capability::RagQuery === $planned) {
            return true;
        }

        return Capability::Chat !== $classified;
    }

    /**
     * The options of the router turn that answers a one-node plan. A planned
     * `rag_query` on a chat turn makes the chat search the user's own
     * knowledge, the way a question from a live voice call does. An
     * assistant keeps its own knowledge scopes.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function routerOptions(TaskPlan $plan, Capability $classified, array $options): array
    {
        if (Capability::Chat === $classified && $plan->isSingleNode() && Capability::RagQuery === $plan->nodes[0]->capability) {
            $options[ChatKnowledgeContextLoader::SEARCH_USER_KNOWLEDGE] = true;
        }

        return $options;
    }
}
