<?php

declare(strict_types=1);

namespace App\Service\RAG;

use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\Shared\SharedChats;
use App\Service\File\LibraryFileMentions;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\Message\ProgressCallback;
use App\Service\Message\WebSearchTopicPolicy;
use App\Service\Project\ProjectTableCounts;
use App\Service\Project\ProjectTurnContext;
use App\Service\Project\ProjectWholeFiles;
use App\Service\RAG\VectorStorage\DTO\RagScope;
use App\Service\Runtime\RuntimeProfile;
use Psr\Log\LoggerInterface;

/**
 * The knowledge-base context of a chat turn: which folders to search,
 * with what limit and threshold, whether an assistant searches at all,
 * and the formatted passages plus their citation sources.
 */
final readonly class ChatKnowledgeContextLoader
{
    /** Turn option: search the user's own library on every real question. */
    public const SEARCH_USER_KNOWLEDGE = 'search_user_knowledge';

    public function __construct(
        private VectorSearchService $vectorSearchService,
        private KnowledgeContextFormatter $knowledgeContextFormatter,
        private LoggerInterface $logger,
        private ?LibraryFileMentions $libraryMentions = null,
        private ?ProjectWholeFiles $wholeFiles = null,
        private ?ProjectTableCounts $tableCounts = null,
        private ?RagScopeResolver $scopeResolver = null,
    ) {
    }

    /**
     * RAG scope for this turn: an explicit caller scope (widget / API
     * `rag_group_key`) wins, then the RuntimeProfile, then the defaults.
     *
     * @param array<string, mixed> $classification
     * @param array<string, mixed> $options
     *
     * @return array{0: string|null, 1: int, 2: float} group key, limit, min score
     */
    public function settings(?RuntimeProfile $profile, array $classification, array $options): array
    {
        $groupKey = $options['rag_group_key'] ?? $classification['rag_group_key'] ?? null;
        $limit = $options['rag_limit'] ?? $classification['rag_limit'] ?? null;
        $minScore = $options['rag_min_score'] ?? $classification['rag_min_score'] ?? null;

        if ($profile instanceof RuntimeProfile) {
            $groupKey ??= $profile->primaryRagGroupKey();
            $limit ??= $profile->ragLimit;
            $minScore ??= $profile->ragMinScore;
        }

        return [
            is_string($groupKey) && '' !== $groupKey ? $groupKey : null,
            null !== $limit ? max(1, min(50, (int) $limit)) : 20,
            null !== $minScore ? max(0.0, min(1.0, (float) $minScore)) : 0.2,
        ];
    }

    /**
     * Where a turn searches: an assistant's folders, or null for the asking
     * person's own scopes.
     *
     * Everybody in a chat several people write in reads the answer, so there
     * nobody's own library is searched. Without an assistant the turn searches
     * the folder of the chat's project, which lies in the account of the chat,
     * and outside a project nothing.
     *
     * @param array<string, mixed> $options
     *
     * @return list<RagScope>|null
     */
    public function turnScopes(?RuntimeProfile $profile, Message $message, array $options): ?array
    {
        $project = $options[ProjectTurnContext::CONTEXT_OPTION] ?? null;
        $folder = $project instanceof ProjectTurnContext ? $project->folder : null;
        $isShared = !empty($options[SharedChats::TURN_OPTION]);
        $assistant = $this->assistantScopes($profile, Message::personOf($message), !$isShared);
        if (null !== $assistant) {
            return $assistant;
        }
        if (null !== $folder) {
            // No file at all is no scope: an empty list of files would open the whole folder.
            return $folder->isEmpty() ? [] : [new RagScope($folder->ownerId, $folder->groupKey, $folder->fileIds ?? [])];
        }
        if (!$isShared) {
            return null;
        }

        return $project instanceof ProjectTurnContext ? [new RagScope($message->getUserId(), $project->groupKey)] : [];
    }

    /**
     * In whose account the searched folder lies.
     *
     * @param list<RagScope>|null $scopes
     */
    private static function ownerOf(?array $scopes, ?string $groupKey, Message $message): int
    {
        foreach ($scopes ?? [] as $scope) {
            if (null !== $groupKey && $scope->groupKey === $groupKey) {
                return $scope->ownerId;
            }
        }

        return $message->getUserId();
    }

    /**
     * Explicit RAG scopes for an assistant chat: exactly the folders the runtime
     * resolved (already intersected with the owner's live grants in
     * {@see \App\Service\Agent\AgentRuntimeResolver}), plus the talking user's
     * own files only when the assistant opts in via `knowledge.includeUserFiles`
     * and `$ownFiles` is not false.
     *
     * Returns null for a non-assistant turn, which keeps the viewer's normal
     * IAM scope expansion. Returning an explicit (possibly empty) list makes an
     * assistant search exactly its knowledge and nothing of the reader's — C6.
     *
     * @return list<RagScope>|null
     */
    public function assistantScopes(?RuntimeProfile $profile, int $viewerId, bool $ownFiles = true): ?array
    {
        if (!$profile instanceof RuntimeProfile || null === $profile->agentId) {
            return null;
        }

        $scopes = [];
        foreach ($profile->ragScopes as $scope) {
            $groupKey = $scope['groupKey'];
            $scopes[] = new RagScope(
                $scope['ownerId'],
                '' === $groupKey ? null : $groupKey,
                $scope['fileIds'] ?? [],
            );
        }
        if ($ownFiles && $profile->includeUserFiles) {
            $scopes[] = $this->scopeResolver?->ownLibrary($viewerId) ?? new RagScope($viewerId, null);
        }

        return $scopes;
    }

    /**
     * A profile's own folder is not an explicit search request. Passing it as
     * "already searching" would skip the greeting check on every assistant turn.
     *
     * @param list<RagScope>|null  $agentScopes
     * @param array<string, mixed> $classification
     * @param array<string, mixed> $options
     */
    public function shouldSearch(
        ?array $agentScopes,
        string $text,
        array $classification,
        array $options,
        bool $isRagQuery,
        int $userId = 0,
    ): bool {
        if (!empty($options['disable_knowledge'])) {
            return false;
        }
        $project = $options[ProjectTurnContext::CONTEXT_OPTION] ?? null;
        if ([] === $agentScopes && (!empty($options[SharedChats::TURN_OPTION]) || ($project instanceof ProjectTurnContext && null !== $project->folder))) {
            // Nothing to search, whatever folder the request names.
            return false;
        }
        $explicit = $options['rag_group_key'] ?? $classification['rag_group_key'] ?? null;

        return \App\Service\Agent\AgentKnowledgeSearchGate::shouldSearch(
            $agentScopes,
            $text,
            (is_string($explicit) && '' !== $explicit)
                || $isRagQuery
                || $this->asksOwnLibrary($agentScopes, $text, $options)
                || $this->namesLibraryDocument($agentScopes, $userId, $text),
        );
    }

    /**
     * A caller that answers without the sorter has nobody to pick the
     * document route, so a real question searches the user's own library.
     * An assistant keeps its own scopes.
     *
     * @param list<RagScope>|null  $agentScopes
     * @param array<string, mixed> $options
     */
    private function asksOwnLibrary(?array $agentScopes, string $text, array $options): bool
    {
        return $this->searchesOwnLibrary($agentScopes, $options)
            && !WebSearchTopicPolicy::isTrivialConversational($text);
    }

    /**
     * A turn that asks for the user's own library searches all of it, not
     * the topic's task-prompt folder. An assistant keeps its own scopes.
     *
     * @param list<RagScope>|null  $agentScopes
     * @param array<string, mixed> $options
     */
    public function searchesOwnLibrary(?array $agentScopes, array $options): bool
    {
        return null === $agentScopes && !empty($options[self::SEARCH_USER_KNOWLEDGE]);
    }

    /**
     * The sorter does not know the library. A question that names one of the
     * user's documents searches it even when the sorter picked a plain chat.
     * An assistant keeps its own scopes.
     *
     * @param list<RagScope>|null $agentScopes
     */
    private function namesLibraryDocument(?array $agentScopes, int $userId, string $text): bool
    {
        if (null !== $agentScopes || null === $this->libraryMentions || $userId <= 0) {
            return false;
        }
        // "Hallo" or "danke" names no document and should not cost a query.
        if (WebSearchTopicPolicy::isTrivialConversational($text)) {
            return false;
        }

        return [] !== $this->libraryMentions->mentioned($userId, $text);
    }

    /**
     * The buffered turn's knowledge search (email, MCP, webhooks, live voice).
     *
     * @param (\Closure(): ?array<int, float>)|null $resolveSharedVector the turn's query embedding, so the memory
     *                                                                   search after this one does not embed the question again
     */
    public function load(
        Message $message,
        string $topic,
        ?string $groupKey = null,
        int $limit = 5,
        float $minScore = 0.3,
        ?array $explicitScopes = null,
        bool $forceUserKnowledge = false,
        ?\Closure $resolveSharedVector = null,
    ): array {
        $resolveSharedVector ??= static fn (): ?array => null;
        if (empty($message->getText())) {
            $this->logger->debug('ChatHandler: Skipping RAG context (empty text)', [
                'topic' => $topic,
                'has_text' => false,
            ]);

            return ['context' => '', 'sources' => []];
        }

        if (!$groupKey) {
            if (!$forceUserKnowledge && 'general' === $topic) {
                $this->logger->debug('ChatHandler: Skipping RAG context (general topic, no group key)', [
                    'topic' => $topic,
                ]);

                return ['context' => '', 'sources' => []];
            }

            if (!$forceUserKnowledge) {
                $groupKey = "TASKPROMPT:{$topic}";
            }
        }

        try {
            error_log('🔍 ChatHandler: Attempting to load RAG context for topic: '.$topic.' (groupKey: '.($groupKey ?? 'user-kb').')');
            error_log('🔍 ChatHandler: Searching RAG with groupKey: '.($groupKey ?? 'user-kb').', query: '.substr($message->getText(), 0, 100));

            $ragResults = $this->searchByTurnVector($message, $groupKey, $limit, $minScore, $explicitScopes, $resolveSharedVector);

            error_log('🔍 ChatHandler: RAG search returned '.count($ragResults).' results');

            if (empty($ragResults) && !$forceUserKnowledge && 'general' !== $topic) {
                $fallbackGroupKey = "TASKPROMPT:{$topic}";
                if ($fallbackGroupKey !== $groupKey) {
                    error_log('🔄 ChatHandler: RAG fallback search with groupKey: '.$fallbackGroupKey);
                    $ragResults = $this->searchByTurnVector($message, $fallbackGroupKey, $limit, $minScore, $explicitScopes, $resolveSharedVector);
                    error_log('🔍 ChatHandler: RAG fallback returned '.count($ragResults).' results');

                    if (!empty($ragResults)) {
                        $groupKey = $fallbackGroupKey;
                    }
                }
            }

            if (empty($ragResults)) {
                return ['context' => '', 'sources' => []];
            }

            $ragContext = $this->knowledgeContextFormatter->formatRagContext($ragResults);

            $this->logger->info('ChatHandler: RAG context loaded', [
                'topic' => $topic,
                'chunks_found' => count($ragResults),
                'user_id' => Message::personOf($message),
                'group_key' => $groupKey,
            ]);

            return [
                'context' => $ragContext,
                'sources' => $this->knowledgeContextFormatter->citationRefs($ragResults),
            ];
        } catch (\Throwable $e) {
            error_log('❌ ChatHandler: RAG context loading failed: '.$e->getMessage());
            error_log('❌ Stack trace: '.$e->getTraceAsString());

            $this->logger->warning('ChatHandler: RAG context loading failed', [
                'topic' => $topic,
                'error' => $e->getMessage(),
                'group_key' => $groupKey,
            ]);

            return ['context' => '', 'sources' => []];
        }
    }

    /**
     * The streamed web chat's knowledge search. Unlike {@see load()} it
     * reuses the turn's shared query embedding, falls back from a topic folder
     * to the task-prompt folder, and reports the search as a progress step.
     * A search of the user's own library ({@see searchesOwnLibrary()}) stays
     * in that library, whatever the topic.
     *
     * @param list<RagScope>|null            $agentScopes
     * @param \Closure(): ?array<int, float> $resolveSharedVector
     *
     * @return array{context: string, sources: list<array<string, mixed>>}
     */
    public function loadForStream(
        Message $message,
        string $topic,
        ?string $ragGroupKey,
        int $ragLimit,
        float $ragMinScore,
        ?array $agentScopes,
        bool $searchKnowledge,
        bool $isRagQuery,
        \Closure $resolveSharedVector,
        PerfTimer $perfTimer,
        ?callable $progressCallback,
        bool $ownLibrary = false,
    ): array {
        $ragContext = '';
        $ragSources = [];
        $ragResultsCount = 0;

        if (!$ragGroupKey && 'general' !== $topic && $searchKnowledge && !$ownLibrary) {
            $ragGroupKey = "TASKPROMPT:{$topic}";
        }

        $ragResults = [];

        if (!empty($message->getText()) && $searchKnowledge) {
            try {
                error_log('🔍 ChatHandler: Attempting to load RAG context for topic: '.$topic.' (groupKey: '.$ragGroupKey.')');

                ProgressCallback::notify($progressCallback, 'searching_files', 'Looking for related files...');

                $perfTimer->start('rag');
                $ragResults = $this->searchByTurnVector($message, $ragGroupKey, $ragLimit, $ragMinScore, $agentScopes, $resolveSharedVector);
                $perfTimer->stop('rag');

                error_log('🔍 ChatHandler: RAG search returned '.count($ragResults).' results');

                if (empty($ragResults) && !$isRagQuery && !$ownLibrary && 'general' !== $topic) {
                    $fallbackGroupKey = "TASKPROMPT:{$topic}";
                    if ($fallbackGroupKey !== $ragGroupKey) {
                        error_log('🔄 ChatHandler: RAG fallback search with groupKey: '.$fallbackGroupKey);
                        $perfTimer->start('rag');
                        $ragResults = $this->searchByTurnVector($message, $fallbackGroupKey, $ragLimit, $ragMinScore, $agentScopes, $resolveSharedVector);
                        $perfTimer->stop('rag');
                        error_log('🔍 ChatHandler: RAG fallback returned '.count($ragResults).' results');

                        if (!empty($ragResults)) {
                            $ragGroupKey = $fallbackGroupKey;
                        }
                    }
                }

                if (!empty($ragResults)) {
                    // In a project chat a short file comes whole, and the server counts its tables.
                    $folderOwner = self::ownerOf($agentScopes, $ragGroupKey, $message);
                    $tableCounts = $this->tableCounts?->block($folderOwner, $ragGroupKey, $ragResults) ?? '';
                    $ragResults = $this->wholeFiles?->complete($folderOwner, $ragGroupKey, $ragResults) ?? $ragResults;
                    $ragContext = $this->knowledgeContextFormatter->formatRagContext($ragResults).$tableCounts;
                    $ragSources = $this->knowledgeContextFormatter->citationRefs($ragResults);
                    $ragResultsCount = count($ragResults);

                    error_log('🔍 ChatHandler: RAG context loaded, total length: '.strlen($ragContext));

                    $this->logger->info('ChatHandler: RAG context loaded', [
                        'topic' => $topic,
                        'chunks_found' => $ragResultsCount,
                        'user_id' => Message::personOf($message),
                        'group_key' => $ragGroupKey,
                    ]);
                }
            } catch (\Throwable $e) {
                error_log('❌ ChatHandler: RAG context loading failed: '.$e->getMessage());
                error_log('❌ Stack trace: '.$e->getTraceAsString());

                $this->logger->warning('ChatHandler: RAG context loading failed', [
                    'topic' => $topic,
                    'error' => $e->getMessage(),
                    'group_key' => $ragGroupKey,
                ]);
                // Continue without RAG context
            }
        } else {
            error_log(sprintf(
                '🔍 ChatHandler: Skipping RAG - groupKey: %s, topic: %s, text empty: %s',
                $ragGroupKey ?? 'none',
                $topic,
                empty($message->getText()) ? 'yes' : 'no'
            ));
        }

        return ['context' => $ragContext, 'sources' => $ragSources];
    }

    /**
     * One knowledge search, by the turn's shared embedding when there is one.
     *
     * @param list<RagScope>|null            $scopes
     * @param \Closure(): ?array<int, float> $resolveSharedVector
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchByTurnVector(Message $message, ?string $groupKey, int $limit, float $minScore, ?array $scopes, \Closure $resolveSharedVector): array
    {
        $sharedVector = $resolveSharedVector();
        if (null !== $sharedVector) {
            // Phase 1a: reuse the shared embedding instead of having
            // VectorSearchService call ->embed() again.
            return $this->vectorSearchService->semanticSearchByVector(
                Message::personOf($message),
                $sharedVector,
                $groupKey,
                limit: $limit,
                minScore: $minScore,
                queryText: (string) $message->getText(),
                explicitScopes: $scopes,
            );
        }

        return $this->vectorSearchService->semanticSearch(
            $message->getText(),
            Message::personOf($message),
            $groupKey,
            limit: $limit,
            minScore: $minScore,
            explicitScopes: $scopes,
        );
    }
}
