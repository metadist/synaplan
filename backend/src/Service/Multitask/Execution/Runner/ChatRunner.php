<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\AI\Service\AiFacade;
use App\AI\Stream\StreamChunk;
use App\AI\Stream\VisibleAnswer;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Service\Agent\Policy\AssistantPlanLimits;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Exception\StreamCancelledException;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\Message\SlashCommandCopy;
use App\Service\ModelConfigService;
use App\Service\Multitask\Execution\FoundOnTheWeb;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\StepConversation;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Execution\UpstreamHandover;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;
use App\Service\Prompt\LanguageDirectiveBuilder;
use App\Service\Prompt\PromptService;
use App\Service\RAG\ChatKnowledgeContextLoader;
use App\Service\RAG\VectorSearchService;
use App\Service\Runtime\RuntimeProfile;
use App\Service\SelfAware\Docs\PlatformDocsRetriever;
use App\Service\SelfAware\SelfAwareConfig;
use App\Service\SelfAware\SelfAwarePromptDecorator;
use App\Service\Usage\AiChatUsageMeter;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Text-capability runner for `chat`, `summarize`, `translate`, `rag_query`.
 *
 * Resolves the model via the existing capability→DEFAULTMODEL chain (ANALYZE
 * for summarize — Text Analytics — CHAT otherwise) keyed by the effective user
 * id. The leftover SUMMARIZE slot is never consulted. The planner picks the
 * task; model resolution stays here. It runs the transform through
 * AiFacade::chat on the upstream text input.
 *
 * `chat` nodes honour `params.topic_id` the same way ChatHandler binds a
 * Task Prompt: the topic's system text is used, and PromptMeta.aiModel pins
 * the model when the user did not pick one for the turn. Missing or unknown
 * topics fall back to the generic assistant prompt — they never fail the node.
 *
 * `rag_query` nodes additionally retrieve knowledge-base context through the
 * same {@see VectorSearchService} the legacy ChatHandler uses (user-selected
 * `rag_group_key` scope when present, whole knowledge base otherwise) and
 * inject it into the system prompt. Retrieval failure degrades to a plain
 * answer — never fails the node.
 */
final readonly class ChatRunner implements TaskRunner
{
    private const LANGUAGE_SAMPLE_CHARS = 200;

    public function __construct(
        private AiFacade $aiFacade,
        private ModelConfigService $modelConfigService,
        private VectorSearchService $vectorSearchService,
        private KnowledgeContextFormatter $knowledgeContextFormatter,
        private PromptService $promptService,
        private LoggerInterface $logger,
        #[Autowire(lazy: true)]
        private ?SelfAwarePromptDecorator $selfAwarePromptDecorator = null,
        #[Autowire(lazy: true)]
        private ?PlatformDocsRetriever $platformDocsRetriever = null,
        private ?SlashCommandCopy $slashCommandCopy = null,
        private ?ChatKnowledgeContextLoader $knowledge = null,
    ) {
    }

    public function supportedCapabilities(): array
    {
        return [Capability::Chat, Capability::Summarize, Capability::Translate, Capability::RagQuery];
    }

    /**
     * @return list<SkillDescriptor>
     */
    public function describe(): array
    {
        return [
            new SkillDescriptor(Capability::Chat, 'Answer with text. Use params.topic_id to bind a specific task topic/system prompt.'),
            new SkillDescriptor(Capability::Summarize, 'Summarize provided text.'),
            new SkillDescriptor(Capability::Translate, 'Translate provided text into a target language (params.target).'),
            new SkillDescriptor(Capability::RagQuery, 'Answer using the user knowledge base (retrieval-augmented).'),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        $inputs = $context->resolveInputs($node);
        $text = $this->stringInput($inputs['text'] ?? null) ?? (string) $context->message->getText();

        if ('' === trim($text)) {
            return NodeResult::failed('no input text for '.$node->capability->value);
        }

        $language = is_string($context->classification['language'] ?? null) ? $context->classification['language'] : ($context->message->getLanguage() ?: 'en');
        $topicBinding = $this->resolveTopicBinding($node, $context, $language);
        $capabilityTag = Capability::Summarize === $node->capability ? 'ANALYZE' : 'CHAT';
        $modelId = $this->resolveModelId($capabilityTag, $context, $topicBinding['modelId']);
        $provider = $modelId ? $this->modelConfigService->getProviderForModel($modelId) : null;
        $modelName = $modelId ? $this->modelConfigService->getModelName($modelId) : null;

        $systemPrompt = $this->systemPrompt($node, $language, $context, $topicBinding['systemPrompt'], $inputs);
        $systemPrompt = $this->decorateSelfAwareTopic($systemPrompt, $node, $context, $text, $modelId);
        $ragChunks = 0;
        $ragSources = [];
        if (Capability::RagQuery === $node->capability) {
            $ragContext = $this->ragContext($text, $context, $ragChunks, $ragSources);
            if ('' === $ragContext && !empty($context->classification['slash_docs'])) {
                $empty = $this->slashCommandCopy?->docsNotFound($language)
                    ?? 'No matching file was found in your knowledge base.';
                $context->streamChunk($empty);

                return NodeResult::ok($empty, [], ['rag_chunks' => 0, 'rag_empty' => true]);
            }
            $systemPrompt .= $ragContext;
        }
        $systemPrompt .= $this->linkedPagesContext($context).$this->answerLanguage($node, $language, $context);

        // Whatever the plan wired, every upstream output reaches the model (a
        // spliced `$nX.text` is already in $text), and so do the earlier turns.
        $handover = UpstreamHandover::missing($node, $context, $text, $inputs);
        if ([] !== $handover) {
            $this->logger->info('ChatRunner: plan did not hand over upstream step output, appending it to the prompt', [
                'node' => $node->id,
                'capability' => $node->capability->value,
                'appended' => UpstreamHandover::labels($handover),
            ]);
        }

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ...StepConversation::forStep($node, $context),
            ['role' => 'user', 'content' => $text.UpstreamHandover::render($handover, $node, $context, $text)],
        ];

        // Stream tokens into the node's card (task_chunk) while accumulating the
        // full text so dependent nodes + assembly still receive the complete output.
        // Only visible answer text passes through — structured reasoning chunks
        // (chain-of-thought from thinking models) must never reach the user (#1067).
        $full = '';
        $finishReason = null;
        $streamOptions = array_filter([
            'provider' => $provider,
            'model' => $modelName,
            'temperature' => 0.3, AiChatUsageMeter::USAGE_SOURCE => 'MULTITASK', AiChatUsageMeter::USAGE_CHAT_ID => $context->message->getChatId(), AiChatUsageMeter::USAGE_AGENT_ID => $context->options['agentId'] ?? null,
        ], static fn ($v) => null !== $v);
        if (is_string($provider) && 'openaicompatible' === strtolower($provider)
            && is_string($modelName) && VisibleAnswer::modelHidesAnswerBehindThinking($modelName)) {
            $streamOptions['disable_thinking'] = true;
        }
        try {
            $response = $this->aiFacade->chatStream(
                $messages,
                static function ($chunk) use (&$full, &$finishReason, $context): void {
                    if (is_array($chunk) && 'finish' === ($chunk['type'] ?? null) && is_string($chunk['finish_reason'] ?? null)) {
                        $finishReason = $chunk['finish_reason'];

                        return;
                    }
                    $piece = StreamChunk::visibleText($chunk);
                    if ('' === $piece) {
                        return;
                    }
                    $full .= $piece;
                    $context->streamChunk($piece);
                },
                $context->userId,
                $streamOptions,
            );
            if (is_string($response['finish_reason'] ?? null) && '' !== $response['finish_reason']) {
                $finishReason = $response['finish_reason'];
            }
        } catch (StreamCancelledException $e) {
            // Not a model failure: the user pressed Stop. Reporting it as a
            // failed node would drop the `cancelled` marker and make the turn
            // persist a second, untranslated cancellation card (#1501).
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->warning('ChatRunner: model call failed', [
                'capability' => $node->capability->value,
                'error' => $e->getMessage(),
            ]);

            return NodeResult::failed($node->capability->value.' failed: '.$e->getMessage());
        }

        // A thinking model can fill the whole completion with reasoning, or cut
        // a JSON tool call in half. That is not a finished answer — marking the
        // step Done leaves the chat with nothing saved (#2264).
        if ('' === trim($full) || VisibleAnswer::isUnusable($full, $finishReason)) {
            $cutOff = VisibleAnswer::failedBecauseOutputWasCut($full, $finishReason);

            return NodeResult::failed($cutOff
                ? 'The model ran out of room before it finished the answer.'
                : $node->capability->value.' produced empty output');
        }

        $metadata = [
            'provider' => $response['provider'] ?? $provider,
            'model' => $response['model'] ?? $modelName,
            'model_id' => $modelId,
            'usage' => $response['usage'] ?? [],
            'facade_metered' => true === ($response['facade_metered'] ?? false),
            'facade_charged_cost' => $response['facade_charged_cost'] ?? null, 'facade_price_known' => $response['facade_price_known'] ?? true,
        ];
        if (Capability::RagQuery === $node->capability) {
            $metadata['rag_chunks'] = $ragChunks;
        }
        if ([] !== $ragSources) {
            $metadata['rag_sources'] = $ragSources;
        }

        return NodeResult::ok($full, [], $metadata);
    }

    /**
     * Resolve the model id for a text node, honouring the user's explicit
     * selection (issue #1069).
     *
     * The legacy single-node ChatHandler resolves the model as
     * `classification.model_id` (the frontend dropdown / "Again" choice) >
     * `classification.override_model_id` (widget config) > capability default.
     * The DAG path previously skipped the first two and always used
     * `getDefaultModel()`, so a user-selected model was silently ignored on any
     * multi-node plan — and an unavailable selection was masked by the system
     * default instead of surfacing an error. Mirror the legacy chain here so the
     * behaviour is identical regardless of which path the classifier picks.
     */
    private function resolveModelId(string $capabilityTag, NodeContext $context, ?int $topicModelId = null): ?int
    {
        $selected = $context->classification['model_id'] ?? null;
        if (is_numeric($selected) && (int) $selected > 0) {
            return $this->usableModelId((int) $selected, $capabilityTag, $context);
        }

        $override = $context->classification['override_model_id'] ?? null;
        if (is_numeric($override) && (int) $override > 0) {
            return $this->usableModelId((int) $override, $capabilityTag, $context);
        }

        if (null !== $topicModelId && $topicModelId > 0) {
            return $this->usableModelId($topicModelId, $capabilityTag, $context);
        }

        return $this->modelConfigService->getDefaultModel($capabilityTag, $context->userId)
            ?? $this->modelConfigService->getDefaultModel('CHAT', $context->userId);
    }

    /**
     * An explicit id still has to be one this member may use. A disallowed id
     * is replaced the same way the single-step chat path does.
     */
    private function usableModelId(int $modelId, string $capabilityTag, NodeContext $context): ?int
    {
        $usable = $this->modelConfigService->resolveUsableModelId($modelId, $capabilityTag, $context->userId);
        if (null !== $usable && $usable > 0) {
            return $usable;
        }

        return $this->modelConfigService->getDefaultModel($capabilityTag, $context->userId)
            ?? $this->modelConfigService->getDefaultModel('CHAT', $context->userId);
    }

    /**
     * @return array{systemPrompt: ?string, modelId: ?int}
     */
    private function resolveTopicBinding(TaskNode $node, NodeContext $context, string $language): array
    {
        if (Capability::Chat !== $node->capability) {
            return ['systemPrompt' => null, 'modelId' => null];
        }

        $topicId = $node->params['topic_id'] ?? null;
        if (!is_string($topicId) || '' === trim($topicId)) {
            return ['systemPrompt' => null, 'modelId' => null];
        }

        $userId = $context->userId ?? 0;
        try {
            $promptData = $this->promptService->getPromptWithMetadata(trim($topicId), $userId, $language);
        } catch (\Throwable $e) {
            $this->logger->warning('ChatRunner: topic binding failed, using generic prompt', [
                'topic_id' => $topicId,
                'error' => $e->getMessage(),
            ]);

            return ['systemPrompt' => null, 'modelId' => null];
        }

        if (null === $promptData) {
            return ['systemPrompt' => null, 'modelId' => null];
        }

        $prompt = $promptData['prompt'] ?? null;
        $text = $prompt instanceof Prompt ? trim($prompt->getPrompt()) : '';
        $metadata = is_array($promptData['metadata'] ?? null) ? $promptData['metadata'] : [];
        $pinned = isset($metadata['aiModel']) && is_numeric($metadata['aiModel']) ? (int) $metadata['aiModel'] : null;

        return [
            'systemPrompt' => '' !== $text ? $text : null,
            'modelId' => (null !== $pinned && $pinned > 0) ? $pinned : null,
        ];
    }

    /**
     * Retrieve knowledge-base context for a `rag_query` node.
     *
     * Scope: the user-selected knowledge group (`rag_group_key` from the chat
     * composer, riding in classification/options) when present, otherwise the
     * user's whole knowledge base. Mirrors the legacy ChatHandler integration
     * (same service, same context block format); any retrieval failure is
     * logged and the node answers without context instead of failing.
     */
    /**
     * @param list<array<string, mixed>> $sources
     */
    private function ragContext(string $query, NodeContext $context, int &$chunks, array &$sources): string
    {
        $groupKey = $context->classification['rag_group_key']
            ?? $context->options['rag_group_key']
            ?? null;
        $limit = $context->options['rag_limit'] ?? null;
        $minScore = $context->options['rag_min_score'] ?? null;

        // A pinned assistant carries its scope in the RuntimeProfile, never
        // as scalar copies (see ChatKnowledgeContextLoader::settings).
        $profile = $context->options['runtime_profile'] ?? $context->classification['runtime_profile'] ?? null;
        $profile = $profile instanceof RuntimeProfile ? $profile : null;
        $explicitScopes = null;
        if ($profile instanceof RuntimeProfile) {
            $groupKey ??= $profile->primaryRagGroupKey();
            $limit ??= $profile->ragLimit;
            $minScore ??= $profile->ragMinScore;
            $explicitScopes = $this->knowledge?->assistantScopes(
                $profile,
                $context->userId ?? Message::personOf($context->message),
            );
        }
        if (!empty($context->options[SharedChats::TURN_OPTION])) {
            // Everybody there reads the answer, so nobody's own library is searched.
            $explicitScopes = $this->knowledge?->turnScopes($profile, $context->message, $context->options) ?? [];
        } elseif (null === $explicitScopes) {
            // A project of somebody else, or one the person sees a part of, names its own folder.
            $explicitScopes = $this->knowledge?->turnScopes($profile, $context->message, $context->options);
        }

        $groupKey = is_string($groupKey) && '' !== $groupKey ? $groupKey : null;
        $limit = null !== $limit ? max(1, min(50, (int) $limit)) : 20;
        $minScore = null !== $minScore ? max(0.0, min(1.0, (float) $minScore)) : 0.2;

        // An assistant with no folders and "also search the user's files" off
        // searches nothing. A null scope list would expand to the viewer's files.
        if ([] === $explicitScopes) {
            return '';
        }

        try {
            $results = $this->vectorSearchService->semanticSearch(
                $query,
                $context->userId ?? Message::personOf($context->message),
                $groupKey,
                limit: $limit,
                minScore: $minScore,
                explicitScopes: $explicitScopes,
            );
        } catch (\Throwable $e) {
            $this->logger->warning('ChatRunner: RAG retrieval failed, answering without context', [
                'error' => $e->getMessage(),
                'group_key' => $groupKey,
            ]);

            return '';
        }

        if ([] === $results) {
            return '';
        }

        $chunks = count($results);
        $sources = $this->knowledgeContextFormatter->citationRefs($results);

        return $this->knowledgeContextFormatter->formatRagContext($results);
    }

    /**
     * Pages the processor already read for the links in this message. When
     * the planner placed a `url_fetch` node, that node carries the content
     * into the chat input and nothing is appended here; otherwise a pasted
     * link would be fetched and then dropped before the model answers.
     */
    private function linkedPagesContext(NodeContext $context): string
    {
        $urlContent = $context->classification['url_content'] ?? null;
        if (!is_string($urlContent) || '' === trim($urlContent)) {
            return '';
        }
        if (in_array(Capability::UrlFetch->value, $context->planCapabilities, true)) {
            return '';
        }

        return "\n\n".$urlContent;
    }

    private function decorateSelfAwareTopic(string $systemPrompt, TaskNode $node, NodeContext $context, string $query, ?int $modelId): string
    {
        if (null === $this->selfAwarePromptDecorator) {
            return $systemPrompt;
        }

        $topicId = $node->params['topic_id'] ?? null;
        $topic = is_string($topicId) ? trim($topicId) : '';
        $isWidget = SelfAwarePromptDecorator::isWidgetConversation(
            $context->classification,
            $context->options,
        );
        $docsHits = null;
        if (SelfAwareConfig::ROUTABLE_TOPIC === $topic && null !== $this->platformDocsRetriever && !$isWidget) {
            $retrievalQuery = trim($query);
            if ('' === $retrievalQuery || 1 === preg_match('/^\/help\b/i', $retrievalQuery)) {
                $retrievalQuery = 'What can you do here?';
            }
            try {
                $docsHits = $this->platformDocsRetriever->retrieve(
                    $retrievalQuery,
                    $context->userId ?? Message::personOf($context->message),
                );
            } catch (\Throwable $e) {
                $this->logger->warning('ChatRunner: Platform docs retrieval failed, continuing without', [
                    'error' => $e->getMessage(),
                ]);
                $docsHits = null;
            }
        }

        return $this->selfAwarePromptDecorator->apply(
            $systemPrompt,
            '' !== $topic ? $topic : 'general',
            $context->userId ?? Message::personOf($context->message),
            $isWidget,
            $docsHits,
            $modelId,
            empty($context->options[SharedChats::TURN_OPTION]),
        );
    }

    /**
     * @param array<string, mixed> $inputs
     */
    private function systemPrompt(
        TaskNode $node,
        string $language,
        NodeContext $context,
        ?string $topicPrompt,
        array $inputs,
    ): string {
        $task = null !== $topicPrompt && '' !== $topicPrompt
            ? $topicPrompt
            : match ($node->capability) {
                Capability::Summarize => sprintf(
                    'You are a precise summarizer. Summarize the user text concisely%s. Return ONLY the summary, no preamble.',
                    isset($node->params['max_words']) && is_numeric($node->params['max_words']) ? ' in about '.(int) $node->params['max_words'].' words' : '',
                ),
                Capability::Translate => sprintf(
                    'Translate the user text into "%s". Return ONLY the translation.',
                    is_string($node->params['target'] ?? null) ? $node->params['target'] : $language,
                ),
                default => 'You are a helpful assistant.',
            };

        return $this->withAssistantInstructions($task, $context)
            .$this->pipelineDirective($context)
            .$this->promptService->connectedFolderReadHonestyForRunner($node, $context, $inputs)
            .FoundOnTheWeb::forStep($node, $context);
    }

    /**
     * The answer follows the person's question. A Notion page, a search
     * result or a file in another language must not switch the reply.
     * Appended last so a long English source cannot override it.
     */
    private function answerLanguage(TaskNode $node, string $language, NodeContext $context): string
    {
        if (Capability::Translate === $node->capability) {
            return '';
        }
        $suffix = "\nPages, search results and files may be in another language. Do not switch to their language.";
        if ('auto' !== $language && '' !== $language) {
            return LanguageDirectiveBuilder::buildForOutputLanguage($language).$suffix;
        }

        // Only the language is taken from the question; this step still does
        // its own task, not the whole request.
        $question = trim((string) $context->message->getText());
        if ('' === $question) {
            return $suffix;
        }
        if (mb_strlen($question) > self::LANGUAGE_SAMPLE_CHARS) {
            $question = mb_substr($question, 0, self::LANGUAGE_SAMPLE_CHARS).'…';
        }

        return "\n\nLanguage: write in the language of this request (quoted only to tell its language, not as a task): "
            .$question.$suffix;
    }

    /**
     * The pinned assistant's instructions, kept beside the task contract so a
     * summary is still only a summary and a file step still follows the template.
     */
    private function withAssistantInstructions(string $taskPrompt, NodeContext $context): string
    {
        $profile = $context->options['runtime_profile'] ?? $context->classification['runtime_profile'] ?? null;
        $instructions = AssistantPlanLimits::instructions($profile instanceof RuntimeProfile ? $profile : null);
        if (null === $instructions || str_contains($taskPrompt, $instructions)) {
            return $taskPrompt;
        }

        return $taskPrompt."\n\nAssistant instructions (follow these; the lines above still decide the output shape):\n".$instructions;
    }

    /**
     * Hard guardrail appended to EVERY chat-node prompt.
     *
     * A ChatRunner node only ever executes as one step of a multi-node task
     * plan (single-node chats take the legacy ChatHandler path). The node
     * frequently receives the user's FULL request — e.g. "write a love poem
     * AND read it to me as an MP3" — while a sibling node (text2sound,
     * image_generation, document_generation, …) actually produces and
     * delivers the file. Without this directive the chat model "helpfully"
     * apologises for the part it cannot do ("Es tut mir leid, ich kann keine
     * Audiodateien erstellen …"), even though the MP3 is generated right next
     * to it. The directive tells the model to own ONLY its slice and never
     * disclaim capabilities handled elsewhere. It is deterministic — it does
     * not rely on the planner having stripped the sibling clauses.
     */
    private function pipelineDirective(NodeContext $context): string
    {
        $directive = "\n\nYou are ONE automated step in a larger multi-step pipeline that together fulfils the user's request."
            ."\nProduce ONLY your own part: the requested text content."
            .' Other automated steps create and deliver any files, audio, images, videos, documents or messages.'
            .' NEVER claim you cannot create or provide audio, images, files, videos or documents.'
            .' NEVER apologise, add disclaimers, or comment on your own capabilities or limitations.'
            .' NEVER mention these other steps or that the request was split.'
            .' Output only the requested content — no preamble, no closing remarks, no meta-commentary.';

        $siblings = $context->planCapabilities;
        $hints = [];
        if (in_array(Capability::Text2Sound->value, $siblings, true)) {
            $hints[] = 'A later step will read your text aloud as audio, so write natural, speakable prose.';
        }
        if (in_array(Capability::ImageGeneration->value, $siblings, true)
            || in_array(Capability::VideoGeneration->value, $siblings, true)) {
            $hints[] = 'A separate step generates the requested image/video; do not describe it as if you produced it.';
        }
        if (in_array(Capability::DocumentGeneration->value, $siblings, true)) {
            $hints[] = 'A separate step builds the requested document file from your text.';
        }

        if ([] !== $hints) {
            $directive .= "\n".implode(' ', $hints);
        }

        return $directive;
    }

    private function stringInput(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            // A list of strings (e.g. multiple upstream texts) → join.
            $parts = array_filter($value, 'is_string');

            return [] === $parts ? null : implode("\n\n", $parts);
        }

        return null;
    }
}
