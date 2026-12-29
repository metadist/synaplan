<?php

namespace App\Service\Message;

use App\AI\Exception\ChatFailureClassifier;
use App\AI\Exception\StructuredOutputViolationException;
use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\JsonResponseDecoder;
use App\AI\StructuredOutput\Schema\SortClassificationSchema;
use App\AI\StructuredOutput\StructuredOutputConfig;
use App\AI\StructuredOutput\StructuredOutputRecovery;
use App\Entity\Agent;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\PromptRepository;
use App\Repository\UserRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\AgentService;
use App\Service\File\ConversationFile;
use App\Service\File\Office\OfficePdfRoutingDecorator;
use App\Service\Message\Capability\SystemCapabilityRegistry;
use App\Service\Message\Routing\RoutingDecision;
use App\Service\Message\Routing\RoutingLayer;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\Prompt\PromptService;
use App\Service\RateLimitService;
use App\Service\SelfAware\SelfAwareConfig;
use App\Service\Usage\RecordedUsage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Message Sorter/Classifier.
 *
 * Classifies incoming messages using AI and sorting prompt from database.
 * Determines BTOPIC (category) and BLANG (language) for proper routing.
 *
 * Workflow:
 * 1. Load sorting prompt from BPROMPTS (tools:sort)
 * 2. Load available topics from BPROMPTS
 * 3. Build prompt with [DYNAMICLIST] and [KEYLIST] replacements
 * 4. Call AI with user message + conversation history
 * 5. Parse AI response (JSON) for BTOPIC and BLANG
 */
final readonly class MessageSorter
{
    /**
     * Supported languages for message classification.
     */
    private const SUPPORTED_LANGUAGES = ['de', 'en', 'it', 'es', 'fr', 'nl', 'pt', 'ru', 'sv', 'tr'];

    /**
     * Completion budget for the classification call.
     *
     * The JSON answer itself is a few dozen tokens, but the SORT binding is
     * routinely a reasoning model (the shipped default is Groq gpt-oss-120b),
     * and those spend the same budget on thinking tokens BEFORE emitting the
     * JSON. When the cap runs out mid-object the response no longer parses and
     * {@see parseResponse()} silently falls back to topic `general` with no
     * BWEBSEARCH and no BMULTI vote — a mis-route plus a pointless planner
     * round-trip, with nothing but a log line to show for it. The headroom is
     * a cap, not a spend: a well-behaved answer still costs the same.
     */
    private const CLASSIFICATION_MAX_TOKENS = 2048;

    /**
     * Character budget for the per-turn file notes added to the history.
     *
     * The sorter used to see history as pure text, so a picture generated two
     * turns ago was invisible and "make the car blue" looked like a brand new
     * image request instead of an edit. One clipped note per turn carrying a
     * file is enough to tell the two apart; the budget keeps the notes inside
     * the existing history window instead of growing it.
     */
    private const FILE_ANNOTATION_BUDGET = 600;

    /**
     * {@see RoutingDecision} fallback reason when the routing model's answer
     * kept failing the schema even after {@see AiFacade::chat()}'s salvage and
     * corrective retry. Distinct from `json_parse_failed` (the model answered,
     * we could not read it) so the two show up separately in routing logs.
     */
    private const FALLBACK_REASON_SCHEMA_VIOLATION = 'schema_violation';

    /**
     * Canonical video resolutions accepted downstream by MediaGenerationService
     * and the Veo provider. Sourced from the mediamaker capability's
     * parameter schema ({@see SystemCapabilityRegistry}) — the single place
     * this enum is now declared — so the AI never leaks an unsupported value
     * (e.g. "8K", "1440p") into the pipeline. Keep
     * MediaGenerationService::SUPPORTED_VIDEO_RESOLUTIONS in sync with the
     * same registry constant.
     */
    private const SUPPORTED_VIDEO_RESOLUTIONS = SystemCapabilityRegistry::MEDIAMAKER_VIDEO_RESOLUTIONS;

    /**
     * Common aliases the AI (or user) might emit, mapped to the canonical
     * values above. Lookup is case-insensitive after normalization.
     */
    private const RESOLUTION_ALIASES = [
        '720' => '720p',
        '720p' => '720p',
        'hd' => '720p',
        'readyhd' => '720p',
        '1080' => '1080p',
        '1080p' => '1080p',
        'fhd' => '1080p',
        'fullhd' => '1080p',
        '4k' => '4K',
        'uhd' => '4K',
        'ultrahd' => '4K',
        '2160' => '4K',
        '2160p' => '4K',
        // Tiers we cannot fulfil: clamp UP-tier requests to 4K (highest we
        // support) and DOWN-tier hints to 1080p so we never forward them raw.
        '8k' => '4K',
        '5k' => '4K',
        '1440' => '1080p',
        '1440p' => '1080p',
        'qhd' => '1080p',
        '2k' => '1080p',
    ];

    public function __construct(
        private AiFacade $aiFacade,
        private PromptRepository $promptRepository,
        private ModelConfigService $modelConfigService,
        private PromptService $promptService,
        private RateLimitService $rateLimitService,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private DiscordNotificationService $discord,
        private StructuredOutputConfig $structuredOutputConfig,
        private ?SelfAwareConfig $selfAwareConfig = null,
        private ?OfficePdfRoutingDecorator $officePdfRouting = null,
        private JsonResponseDecoder $jsonDecoder = new JsonResponseDecoder(),
        private ChatFailureClassifier $failureClassifier = new ChatFailureClassifier(),
        private ?AgentConfig $agentConfig = null,
        private ?AgentService $agentService = null,
        private ?UserRepository $users = null,
        private ?GeneratedMediaTextRenderer $mediaTextRenderer = null,
        private ?ConnectedSystemsHint $connectedSystems = null,
    ) {
    }

    /**
     * Classify message and determine topic + language.
     *
     * @param array    $messageData         Message data (BTEXT, BFILETEXT, etc.)
     * @param array    $conversationHistory Previous messages in thread
     * @param int|null $userId              User ID for model config
     * @param int|null $chatId              the chat, for the sorter's prompt cache key; none without one
     *
     * @return array ['topic' => string, 'language' => string, 'raw_response' => string]
     */
    public function classify(array $messageData, array $conversationHistory = [], ?int $userId = null, ?int $chatId = null): array
    {
        $this->logger->info('MessageSorter: Starting classification', [
            'user_id' => $userId,
            'has_file' => !empty($messageData['BFILETEXT']),
            'history_count' => count($conversationHistory),
        ]);

        // STEP 1: Check for rule-based routing (user-defined task prompts with selection rules)
        if ($userId) {
            $ruleBasedTopic = $this->checkRuleBasedRouting($messageData, $conversationHistory, $userId);
            if ($ruleBasedTopic) {
                $this->logger->info('MessageSorter: ✅ Rule-based routing matched', [
                    'topic' => $ruleBasedTopic,
                    'user_id' => $userId,
                ]);

                $promptMetadata = [];
                $promptData = $this->promptService->getPromptWithMetadata($ruleBasedTopic, $userId);
                if ($promptData) {
                    $promptMetadata = $promptData['metadata'] ?? [];
                }

                // Deterministic: a user-authored selection rule matched, no LLM
                // ran. Full confidence — see RoutingDecision::deterministic().
                $ruleBasedDecision = RoutingDecision::deterministic(RoutingLayer::AiSorting, $ruleBasedTopic);

                return array_merge([
                    'topic' => $ruleBasedTopic,
                    'language' => $messageData['BLANG'] ?? 'en',
                    // No LLM ran on the rule-based path, so there is no
                    // BWEBSEARCH vote. The final web-search decision is made by
                    // WebSearchTopicPolicy in MessageProcessor (the user can
                    // still ask for a search explicitly).
                    'web_search' => false,
                    // No LLM ran, so there is no BREADPAGES vote either.
                    'read_pages' => null,
                    // Likewise no BMULTI vote — null keeps the planner's own
                    // decision in charge for rule-matched turns.
                    'multi_step' => null,
                    'raw_response' => 'Rule-based routing',
                    'prompt_metadata' => $promptMetadata,
                    'sorting_model_id' => null,
                    'sorting_provider' => null,
                    'sorting_model_name' => null,
                ], $ruleBasedDecision->toClassificationFields());
            }
        }

        // STEP 2: Get sorting prompt
        $sortingPrompt = $this->promptRepository->findByTopic('tools:sort', 0);

        if (!$sortingPrompt) {
            $this->logger->error('MessageSorter: Sorting prompt not found');

            $missingPromptDecision = RoutingDecision::fallback('general', 'sorting_prompt_missing');

            return array_merge([
                'topic' => 'general',
                'language' => $messageData['BLANG'] ?? 'en',
                'raw_response' => '',
            ], $missingPromptDecision->toClassificationFields());
        }

        // Get all available topics (exclude tools:* internal topics).
        $topics = $this->promptRepository->getAllTopics(0, $userId, excludeTools: true);
        $topicsWithDesc = $this->promptRepository->getTopicsWithDescriptions(0, '', $userId, excludeTools: true);
        [$topics, $topicsWithDesc] = $this->appendRoutableAssistants($topics, $topicsWithDesc, $userId);
        if (null !== $this->selfAwareConfig && !$this->selfAwareConfig->isEnabled($userId)) {
            $topics = array_values(array_filter(
                $topics,
                static fn (string $topic): bool => SelfAwareConfig::ROUTABLE_TOPIC !== $topic,
            ));
            $topicsWithDesc = array_values(array_filter(
                $topicsWithDesc,
                static fn (array $item): bool => SelfAwareConfig::ROUTABLE_TOPIC !== $item['topic'],
            ));
        }

        if (null !== $this->officePdfRouting) {
            $topicsWithDesc = $this->officePdfRouting->decorateTopics($topicsWithDesc);
        }

        // Build dynamic list and key list for prompt
        $dynamicList = $this->buildDynamicList($topicsWithDesc);
        $keyList = implode(' | ', array_map(fn ($t): string => '"'.$t.'"', $topics));
        $langList = implode(' | ', array_map(fn ($l): string => '"'.$l.'"', self::SUPPORTED_LANGUAGES));

        $this->logger->info('MessageSorter: Dynamic list built', [
            'user_id' => $userId,
            'topics_count' => count($topics),
            'topics' => $topics,
            'descriptions_count' => count($topicsWithDesc),
            'dynamic_list' => substr($dynamicList, 0, 500),
            'key_list' => $keyList,
        ]);

        // Replace placeholders in sorting prompt
        $promptText = $sortingPrompt->getPrompt();
        $promptText = str_replace('[DYNAMICLIST]', $dynamicList, $promptText);
        $promptText = str_replace('[KEYLIST]', $keyList, $promptText);
        $promptText = str_replace('[LANGLIST]', $langList, $promptText);
        if (null !== $this->officePdfRouting) {
            $promptText = $this->officePdfRouting->decoratePrompt($promptText);
        }
        // Connected systems (MCP servers, a mailbox) the BMULTI vote has to
        // know about — appended, not templated, so stored prompt rows need no
        // migration. Empty for users without a connection: their prompt is unchanged.
        if (null !== $this->connectedSystems) {
            $promptText .= $this->connectedSystems->renderForSorter($userId);
        }

        // Build messages array for AI
        $messages = [
            ['role' => 'system', 'content' => $promptText],
        ];

        // Add conversation history (truncated)
        $fileAnnotationBudget = self::FILE_ANNOTATION_BUDGET;
        foreach ($conversationHistory as $msg) {
            if ('IN' === $msg->getDirection()) {
                $msgText = $this->modelFacingText($msg->getText());
                if ($msg->getFileText()) {
                    $msgText .= ' User provided a file: '.$msg->getFileType().', saying: \''.substr($msg->getFileText(), 0, 200).'\'';
                }
                $msgText .= $this->fileAnnotation($msg, $fileAnnotationBudget);
                $messages[] = ['role' => 'user', 'content' => $msgText];
            } elseif ('OUT' === $msg->getDirection()) {
                // Truncate assistant responses
                $modelText = $this->modelFacingText($msg->getText());
                $assistantText = substr($modelText, 0, 200);
                if (strlen($modelText) > 200) {
                    $assistantText .= '...';
                }
                $assistantText .= $this->fileAnnotation($msg, $fileAnnotationBudget);
                $messages[] = ['role' => 'assistant', 'content' => '['.$msg->getId().'] '.$assistantText];
            }
        }

        // Add current message as JSON
        $currentMessageJson = json_encode($messageData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $messages[] = ['role' => 'user', 'content' => $currentMessageJson];

        // Get user's preferred sorting model from DB
        $modelId = $this->modelConfigService->getDefaultModel('SORT', $userId);
        $provider = null;
        $modelName = null;

        if ($modelId) {
            $provider = $this->modelConfigService->getProviderForModel($modelId);
            $modelName = $this->modelConfigService->getModelName($modelId);
        }

        try {
            $aiOptions = [
                'provider' => $provider, 'model' => $modelName,
                'temperature' => 0.1, // Low temperature for consistent classification
                'max_tokens' => self::CLASSIFICATION_MAX_TOKENS, 'caller_meters' => true, 'usage_action' => 'SORTING',
            ] + \App\AI\Provider\PromptCacheKey::optionForChatStep($chatId, \App\AI\Provider\PromptCacheKey::STEP_SORT);

            // Enum-constrains BTOPIC/BLANG/BMEDIA/BINPUTMODE/BRESOLUTION on
            // providers that support it (StructuredOutputCapability decides
            // per provider/model/streaming — a no-op everywhere else, see
            // parseResponse()'s server-side BTOPIC validation below for the
            // fallback path). Gated by the STRUCTURED_OUTPUT.ENABLED kill
            // switch — see StructuredOutputConfig.
            if ($this->structuredOutputConfig->isEnabled($userId)) {
                $aiOptions['structured_output'] = SortClassificationSchema::build($topics, self::SUPPORTED_LANGUAGES);
            }

            // Call AI for sorting
            $response = $this->aiFacade->chat($messages, $userId, $aiOptions);

            $aiResponse = $response['content'];

            $recovery = $response[StructuredOutputRecovery::RESPONSE_KEY] ?? null;
            if (is_string($recovery)) {
                // The answer is schema-valid, but it took the healing loop to
                // get there. Logged at warning level on purpose: a recurring
                // recovery means the sorter prompt or schema needs fixing.
                $this->logger->warning('MessageSorter: classification came from the structured-output healing loop', [
                    'recovery' => $recovery,
                    'provider' => $response['provider'] ?? $provider,
                    'model' => $response['model'] ?? $modelName,
                    'user_id' => $userId,
                ]);
            }

            $recordedSortingUsage = $this->recordSortingUsage($userId, $modelId, $response);

            $this->logger->info('MessageSorter: AI response received', [
                'provider' => $response['provider'],
                'response_length' => strlen($aiResponse),
                'raw_response' => $aiResponse,
            ]);

            // Parse JSON response
            $parsed = $this->parseResponse($aiResponse, $messageData, $topics);

            // Distinguish a genuine classification from a silent fallback —
            // see RoutingDecision's docblock for the exact ambiguity this
            // closes (a JSON parse failure and a confident "general" used to
            // be indistinguishable in the log, both source=ai_sorting).
            $routingDecision = $this->buildRoutingDecision($parsed, $recordedSortingUsage);

            if ($routingDecision->isFallback()) {
                $this->logger->warning('MessageSorter: ⚠️ Classification fell back (low confidence)', [
                    'topic' => $parsed['topic'],
                    'confidence' => $routingDecision->confidence,
                    'fallback_reason' => $routingDecision->fallbackReason,
                    'discarded_alternatives' => $routingDecision->discardedAlternatives,
                    'raw_ai_response' => $aiResponse,
                ]);
            }

            $this->logger->info('MessageSorter: ✅ Classification result', [
                'topic' => $parsed['topic'],
                'language' => $parsed['language'],
                'web_search' => $parsed['web_search'] ?? false,
                'read_pages' => $parsed['read_pages'] ?? null,
                'multi_step' => $parsed['multi_step'] ?? null,
                'media_type' => $parsed['media_type'] ?? null,
                'duration' => $parsed['duration'] ?? null,
                'resolution' => $parsed['resolution'] ?? null,
                'input_mode' => $parsed['input_mode'] ?? null,
                'confidence' => $routingDecision->confidence,
                'raw_ai_response' => $aiResponse,
            ]);

            // Send Discord notification for debugging classification issues
            $this->discord->notifyClassification(
                $messageData['BTEXT'] ?? '',
                [
                    'topic' => $parsed['topic'],
                    'language' => $parsed['language'],
                    'media_type' => $parsed['media_type'] ?? null,
                    'duration' => $parsed['duration'] ?? null,
                    'resolution' => $parsed['resolution'] ?? null,
                    'input_mode' => $parsed['input_mode'] ?? null,
                    'raw_response' => $aiResponse,
                ],
                $userId
            );

            $promptMetadata = [];
            if (!empty($parsed['topic'])) {
                $promptData = $this->promptService->getPromptWithMetadata($parsed['topic'], $userId ?? 0);
                if ($promptData) {
                    $promptMetadata = $promptData['metadata'] ?? [];
                }
            }

            // Carry the LLM's BWEBSEARCH vote through unchanged. The final
            // web-search decision is made by WebSearchTopicPolicy in
            // MessageProcessor, which trusts this vote unless the prompt
            // explicitly opts in/out or the topic cannot consume web context.
            return array_merge([
                'topic' => $parsed['topic'],
                'language' => $parsed['language'],
                'web_search' => $parsed['web_search'] ?? false,
                'read_pages' => $parsed['read_pages'] ?? null,
                'multi_step' => $parsed['multi_step'] ?? null,
                'media_type' => $parsed['media_type'] ?? null,
                'duration' => $parsed['duration'] ?? null,
                'resolution' => $parsed['resolution'] ?? null,
                'input_mode' => $parsed['input_mode'] ?? null,
                'raw_response' => $aiResponse,
                'prompt_metadata' => $promptMetadata,
                'sorting_model_id' => $modelId,
                'sorting_provider' => $response['provider'] ?? $provider,
                'sorting_model_name' => $response['model'] ?? $modelName,
                // Usage taximeter: charged cost + tokens of the sorting call so
                // the chat display can list the routing model for this turn.
                'sorting_usage' => null !== $recordedSortingUsage ? [
                    'cost' => $recordedSortingUsage->chargedCost,
                    'tokens' => $recordedSortingUsage->totalTokens,
                    'prompt_tokens' => $recordedSortingUsage->promptTokens,
                    'completion_tokens' => $recordedSortingUsage->completionTokens,
                    'price_known' => $recordedSortingUsage->priceKnown,
                ] : null,
            ], $routingDecision->toClassificationFields());
        } catch (StructuredOutputViolationException $e) {
            // The facade already tried salvage + one corrective retry. The
            // routing model still could not produce a schema-valid vote — but
            // routing has a safe default, and a routing hiccup must never kill
            // the whole turn (the user saw a raw "Groq chat error" bubble for
            // exactly this). Fall back to `general` and let the answering
            // model handle the message.
            $this->logger->error('MessageSorter: structured output unrecoverable, falling back to general', [
                'error' => $e->getMessage(),
                'provider' => $e->getProviderName(),
                'schema' => $e->getSchemaName(),
                'user_id' => $userId,
            ]);

            $violationDecision = RoutingDecision::fallback('general', self::FALLBACK_REASON_SCHEMA_VIOLATION);

            return array_merge([
                'topic' => 'general',
                'language' => $messageData['BLANG'] ?? 'en',
                'web_search' => false,
                'read_pages' => null,
                'multi_step' => null,
                'raw_response' => '',
                'sorting_model_id' => $modelId,
                'sorting_provider' => $provider,
                'sorting_model_name' => $modelName,
            ], $violationDecision->toClassificationFields());
        } catch (\App\AI\Exception\ProviderException $e) {
            $reason = $this->failureClassifier->classify($e);

            // An auth or quota failure is an account/setup problem: it carries
            // instructions the user must act on and would hit the answering
            // call the very same way, so routing to `general` would only hide
            // the real cause. Every other provider failure is a routing hiccup
            // that must not kill the whole turn.
            if (!$reason->suggestsOtherModel()) {
                $this->logger->error('MessageSorter: AI Provider failed — rethrowing, another model would not help', [
                    'error' => $e->getMessage(),
                    'provider' => $e->getProviderName(),
                    'context' => $e->getContext(),
                    'reason' => $reason->value,
                ]);

                throw $e;
            }

            $this->logger->error('MessageSorter: AI Provider failed — falling back to general', [
                'error' => $e->getMessage(),
                'provider' => $e->getProviderName(),
                'context' => $e->getContext(),
                'reason' => $reason->value,
            ]);

            $exceptionDecision = RoutingDecision::fallback('general', 'provider_error:'.$reason->value);

            return array_merge([
                'topic' => 'general',
                'language' => $messageData['BLANG'] ?? 'en',
                'raw_response' => '',
            ], $exceptionDecision->toClassificationFields());
        } catch (\Throwable $e) {
            $this->logger->error('MessageSorter: Classification failed', [
                'error' => $e->getMessage(),
            ]);

            $exceptionDecision = RoutingDecision::fallback('general', 'exception:'.$e::class);

            return array_merge([
                'topic' => 'general',
                'language' => $messageData['BLANG'] ?? 'en',
                'raw_response' => '',
            ], $exceptionDecision->toClassificationFields());
        }
    }

    /**
     * Build the {@see RoutingDecision} for a completed AI-sorting call from
     * {@see self::parseResponse()}'s output.
     *
     * Two failure modes collapse into the same `topic: general` today, and
     * this is where they get told apart again: a JSON parse failure
     * (`parse_failed`) versus the AI returning a `BTOPIC` outside the valid
     * enum, which {@see self::validateTopic()} already silently corrected to
     * `general` before this method ever sees it (`raw_topic !== topic`).
     */
    private function buildRoutingDecision(array $parsed, ?RecordedUsage $usage): RoutingDecision
    {
        $cost = $usage?->chargedCost;

        if ($parsed['parse_failed'] ?? false) {
            return RoutingDecision::fallback((string) $parsed['topic'], 'json_parse_failed');
        }

        $rawTopic = $parsed['raw_topic'] ?? null;
        if (is_string($rawTopic) && $rawTopic !== $parsed['topic']) {
            return new RoutingDecision(
                RoutingLayer::AiSorting,
                (string) $parsed['topic'],
                confidence: 0.3,
                discardedAlternatives: [$rawTopic],
                cost: $cost,
                fallbackReason: 'invalid_topic',
            );
        }

        return new RoutingDecision(RoutingLayer::AiSorting, (string) $parsed['topic'], confidence: 1.0, cost: $cost);
    }

    /**
     * Check for rule-based routing using user-defined task prompts with selection rules
     * This happens BEFORE AI sorting and takes priority.
     *
     * @param array $messageData         Message data
     * @param array $conversationHistory Conversation history
     * @param int   $userId              User ID
     *
     * @return string|null Topic if matched, null otherwise
     */
    private function checkRuleBasedRouting(array $messageData, array $conversationHistory, int $userId): ?string
    {
        $messageText = $messageData['BTEXT'] ?? '';

        if (empty($messageText)) {
            return null;
        }

        // Get all prompts with selection rules (user-specific + system)
        // All prompts included regardless of language so rules always apply
        $prompts = $this->promptRepository->findPromptsWithSelectionRules($userId, '');

        $this->logger->info('MessageSorter: Checking rule-based routing', [
            'user_id' => $userId,
            'prompts_with_rules' => count($prompts),
            'message_text' => substr($messageText, 0, 100),
        ]);

        // Check each prompt's selection rules
        foreach ($prompts as $prompt) {
            $selectionRules = $prompt->getSelectionRules();

            if ($this->promptService->matchesSelectionRules($selectionRules, $messageText, $conversationHistory)) {
                $this->logger->info('MessageSorter: Selection rules matched', [
                    'topic' => $prompt->getTopic(),
                    'rules' => substr($selectionRules ?? '', 0, 100),
                ]);

                return $prompt->getTopic();
            }
        }

        return null;
    }

    /**
     * One compact note naming the files a history turn carries, so the model
     * can tell "edit the picture we just made" from "make me a new picture".
     *
     * Reads the message entities only — uploads through the attachment
     * relation, generated media through the legacy path column — so the hot
     * path stays query-free. Returns an empty string once the shared budget is
     * spent or the turn has no file.
     */
    private function modelFacingText(?string $text): string
    {
        return null !== $this->mediaTextRenderer
            ? $this->mediaTextRenderer->forModel($text)
            : GeneratedMediaTextRenderer::renderModel((string) $text);
    }

    private function fileAnnotation(Message $message, int &$budget): string
    {
        if ($budget <= 0) {
            return '';
        }

        $names = [];
        foreach ($message->getFiles() as $file) {
            $names[basename($file->getFilePath())] = true;
        }

        $legacyPath = $message->getFilePath();
        if ('' !== $legacyPath) {
            $names[basename($legacyPath)] = true;
        }

        if ([] === $names) {
            return '';
        }

        $names = array_slice(array_keys($names), 0, 3);
        $kind = ConversationFile::categoryForPath($names[0]);
        $verb = 'OUT' === $message->getDirection() ? 'Generated' : 'Uploaded';

        $annotation = ' ['.$verb.' '.$kind.' file: '.implode(', ', $names).']';
        if (mb_strlen($annotation) > $budget) {
            return '';
        }

        $budget -= mb_strlen($annotation);

        return $annotation;
    }

    /**
     * When AGENTS.ROUTABLE_ENABLED is on, published routable assistants join
     * the sorter topic list as `agent:{slug}`. Flag off leaves the lists
     * identical so characterization snapshots stay stable.
     *
     * @param list<string>                                    $topics
     * @param list<array{topic: string, description: string}> $topicsWithDesc
     *
     * @return array{0: list<string>, 1: list<array{topic: string, description: string}>}
     */
    private function appendRoutableAssistants(array $topics, array $topicsWithDesc, ?int $userId): array
    {
        if (null === $userId || null === $this->agentConfig || null === $this->agentService || null === $this->users) {
            return [$topics, $topicsWithDesc];
        }
        if (!$this->agentConfig->isEnabled($userId) || !$this->agentConfig->isRoutableEnabled($userId)) {
            return [$topics, $topicsWithDesc];
        }

        $user = $this->users->find($userId);
        if (!$user instanceof User) {
            return [$topics, $topicsWithDesc];
        }

        foreach ($this->agentService->routableForUser($user) as $agent) {
            $topic = Agent::TOPIC_PREFIX.$agent->getSlug();
            if (in_array($topic, $topics, true)) {
                continue;
            }
            $topics[] = $topic;
            $topicsWithDesc[] = [
                'topic' => $topic,
                'description' => $agent->getDescription() ?? $agent->getName(),
            ];
        }

        return [$topics, $topicsWithDesc];
    }

    /**
     * Build dynamic list of topics with descriptions.
     */
    private function buildDynamicList(array $topicsWithDesc): string
    {
        $list = [];
        foreach ($topicsWithDesc as $item) {
            $list[] = "- \"{$item['topic']}\": {$item['description']}";
        }

        return implode("\n", $list);
    }

    /**
     * Parse AI response JSON.
     *
     * @param list<string> $validTopics Topics valid for this user, used to
     *                                  server-side validate BTOPIC (see
     *                                  {@see self::validateTopic()}) — a
     *                                  belt-and-suspenders check independent
     *                                  of the schema's enum, since providers
     *                                  without structured-output support fall
     *                                  back to the prose instruction and can
     *                                  still invent a topic
     */
    private function parseResponse(string $response, array $originalData, array $validTopics = []): array
    {
        $decoded = $this->jsonDecoder->decode($response);

        if (!$decoded->success) {
            $this->logger->warning('MessageSorter: Failed to parse JSON response', [
                'error' => $decoded->errorReason,
                'response' => substr(trim($response), 0, 200),
            ]);

            // Fallback to original values or defaults
            return [
                'topic' => $this->validateTopic($originalData['BTOPIC'] ?? 'general', $validTopics),
                'raw_topic' => null,
                'parse_failed' => true,
                'language' => $originalData['BLANG'] ?? 'en',
                'web_search' => false,
                'read_pages' => null,
                'multi_step' => null,
                'media_type' => null,
                'duration' => null,
                'resolution' => null,
                'input_mode' => null,
            ];
        }

        $data = $decoded->data;

        // BWEBSEARCH counts as a vote for search only as 1, true, "1" or
        // "true". Anything else — "false", "yes", "on", garbage — is no vote,
        // so malformed sorter output can never trigger a search.
        $webSearch = in_array($data['BWEBSEARCH'] ?? null, [1, true, '1', 'true'], true);

        // Parse BREADPAGES (0 = snippets only, 2 or 3 = dump that many
        // result pages into the answer prompt). Null when the model omitted
        // the field (older prompt / dropped key) so ReadPagesPolicy can
        // tell "no vote" from an explicit 0. A search vote of 0 forces 0.
        $readPages = null;
        if (array_key_exists('BREADPAGES', $data) && null !== $data['BREADPAGES'] && is_numeric($data['BREADPAGES'])) {
            $readPages = ReadPagesPolicy::clamp((int) $data['BREADPAGES']);
        }
        if (!$webSearch) {
            $readPages = 0;
        }

        // Parse BMULTI — the sorter's vote on whether answering this
        // message takes more than one step. Stays null when the model omitted
        // the field (older seeded prompt, model that drops unknown keys) so
        // downstream consumers can tell "no vote" from an explicit "no".
        $multiStep = null;
        if (array_key_exists('BMULTI', $data) && null !== $data['BMULTI']) {
            $multiStep = filter_var($data['BMULTI'], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
        }

        // Parse BMEDIA for mediamaker topic (image, video, audio)
        $mediaType = null;
        if (isset($data['BMEDIA']) && is_string($data['BMEDIA'])) {
            $mediaType = $this->normalizeMediaType($data['BMEDIA']);
        }

        // Parse BDURATION for video generation (integer seconds)
        $duration = null;
        if (isset($data['BDURATION']) && is_numeric($data['BDURATION'])) {
            $duration = (int) $data['BDURATION'];
            // Sanity check: duration should be between 1 and 120 seconds
            if ($duration < 1 || $duration > 120) {
                $duration = null;
            }
        }

        // Parse BINPUTMODE (text_only or reference_images) when present
        $inputMode = null;
        if (isset($data['BINPUTMODE']) && is_string($data['BINPUTMODE'])) {
            $inputMode = strtolower(trim($data['BINPUTMODE']));
            if (!in_array($inputMode, SystemCapabilityRegistry::MEDIAMAKER_INPUT_MODES, true)) {
                $inputMode = null;
            }
        }

        // Parse BRESOLUTION for video generation. Accept the canonical
        // values directly and translate common aliases (e.g. "uhd",
        // "fullhd", "8k") so we never forward unsupported strings to the
        // provider. Anything we cannot map is dropped (returns null) so
        // downstream code falls back to the configured default.
        $resolution = null;
        if (isset($data['BRESOLUTION']) && (is_string($data['BRESOLUTION']) || is_int($data['BRESOLUTION']))) {
            $resolution = $this->normalizeResolution((string) $data['BRESOLUTION']);
        }

        $topic = $data['BTOPIC'] ?? $originalData['BTOPIC'] ?? 'general';

        return [
            'topic' => $this->validateTopic($topic, $validTopics),
            // The AI's raw, pre-validation claim — RoutingDecision compares
            // this against the validated topic above to tell "the AI
            // confidently chose general" apart from "the AI hallucinated an
            // out-of-enum topic and validateTopic() corrected it".
            'raw_topic' => (string) $topic,
            'parse_failed' => false,
            'language' => $data['BLANG'] ?? $originalData['BLANG'] ?? 'en',
            'web_search' => $webSearch,
            'read_pages' => $readPages,
            'multi_step' => $multiStep,
            'media_type' => $mediaType,
            'duration' => $duration,
            'resolution' => $resolution,
            'input_mode' => $inputMode,
        ];
    }

    /**
     * Server-side validation of BTOPIC, independent of the schema's `enum`
     * constraint on {@see SortClassificationSchema}.
     *
     * The schema only constrains providers with structured-output support
     * (see {@see \App\AI\StructuredOutput\StructuredOutputCapability}) — every
     * other provider still answers from prose instructions alone and can
     * invent a topic outside the list, or a strict-mode-incapable provider
     * can ignore the enum. Previously this field ran through completely
     * unvalidated (`$data['BTOPIC'] ?? ... ?? 'general'`), silently routing
     * to whatever string the model produced. An empty `$validTopics` list
     * (e.g. a call site that never loaded the topic catalog) skips the check
     * rather than rejecting every topic.
     *
     * @param list<string> $validTopics
     */
    private function validateTopic(string $topic, array $validTopics): string
    {
        if ([] === $validTopics || in_array($topic, $validTopics, true)) {
            return $topic;
        }

        $this->logger->warning('MessageSorter: AI returned invalid BTOPIC, falling back to general', [
            'invalid_topic' => $topic,
            'valid_topics' => $validTopics,
        ]);

        return 'general';
    }

    /**
     * Normalize a free-form resolution string into one of the
     * canonical SUPPORTED_VIDEO_RESOLUTIONS values, or null when unknown.
     *
     * Strips spaces and dashes ("4 K" / "4-K" → "4k"), folds case, and
     * resolves aliases via RESOLUTION_ALIASES.
     */
    private function normalizeResolution(string $raw): ?string
    {
        $value = trim($raw);
        if ('' === $value) {
            return null;
        }

        if (in_array($value, self::SUPPORTED_VIDEO_RESOLUTIONS, true)) {
            return $value;
        }

        $key = preg_replace('/[\s\-_]+/', '', strtolower($value));
        if (!is_string($key) || '' === $key) {
            return null;
        }

        return self::RESOLUTION_ALIASES[$key] ?? null;
    }

    /**
     * Record token usage for the sorting AI call.
     *
     * Returns the recorded token/cost figures (or null when nothing was
     * recorded) so classify() can surface them to the usage taximeter.
     */
    private function recordSortingUsage(?int $userId, ?int $modelId, array $response): ?RecordedUsage
    {
        if (!$userId) {
            return null;
        }

        try {
            $user = $this->em->getRepository(User::class)->find($userId);
            if (!$user) {
                return null;
            }

            return \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, 'SORTING', [
                'usage' => $response['usage'] ?? [],
                'model_id' => $modelId,
                'provider' => $response['provider'] ?? '',
                'model' => $response['model'] ?? '',
                'input_text' => '',
                'response_text' => $response['content'] ?? '',
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('MessageSorter: Failed to record sorting usage', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
            ]);

            return null;
        }
    }

    /**
     * Normalize media type string to standard values.
     */
    private function normalizeMediaType(string $value): ?string
    {
        $value = strtolower(trim($value));

        return match ($value) {
            'audio', 'sound', 'voice', 'tts', 'text2sound', 'speech', 'mp3', 'wav', 'ogg' => 'audio',
            'video', 'vid', 'text2vid', 'film', 'clip', 'animation' => 'video',
            'image', 'img', 'picture', 'pic', 'text2pic', 'photo' => 'image',
            default => null,
        };
    }
}
