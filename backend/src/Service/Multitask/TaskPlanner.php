<?php

declare(strict_types=1);

namespace App\Service\Multitask;

use App\AI\Provider\PromptCacheKey;
use App\AI\Service\AiFacade;
use App\AI\Stream\VisibleAnswer;
use App\AI\StructuredOutput\JsonResponseDecoder;
use App\AI\StructuredOutput\Schema\TaskPlanSchema;
use App\AI\StructuredOutput\StructuredOutputConfig;
use App\Entity\Message;
use App\Model\FileCategory;
use App\Repository\PromptRepository;
use App\Repository\UserRepository;
use App\Service\Agent\Policy\AssistantPlanLimits;
use App\Service\Agent\Policy\AssistantSkillGate;
use App\Service\Agent\Policy\SkillPolicy;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Connection\PlannerChannelList;
use App\Service\Context\AttachmentDigest;
use App\Service\Context\TokenEstimator;
use App\Service\File\ConversationFile;
use App\Service\File\ConversationFileCatalog;
use App\Service\File\FileTypeResolver;
use App\Service\File\Office\OfficePdfRoutingDecorator;
use App\Service\Message\SpokenInput;
use App\Service\ModelConfigService;
use App\Service\Multitask\Execution\IncognitoPlanSteps;
use App\Service\Multitask\Plan\AttachedDocumentPlan;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\ImageFileWorkArbitration;
use App\Service\Multitask\Plan\RawReadReply;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\Plan\TaskPlanNormalizer;
use App\Service\Multitask\Plan\TaskPlanValidator;
use App\Service\Multitask\Skill\SkillCatalog;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Prompt\PromptService;
use App\Service\Prompt\TimeContextBuilder;
use App\Service\Prompt\TurnContextBlock;
use App\Service\RateLimitService;
use App\Service\Runtime\RuntimeProfile;
use App\Service\SelfAware\SelfAwareConfig;
use Psr\Log\LoggerInterface;

/**
 * Turns an inbound message into a validated {@see TaskPlan} using the planner
 * model (DEFAULTMODEL.PLAN, falling back to SORT).
 *
 * Robustness is the whole point: ANY problem — missing prompt, provider error,
 * non-JSON output, schema-invalid plan — degrades to a safe single-`chat` plan
 * so a turn is never broken by the planner. Custom user topics are preserved by
 * carrying the topic id into the fallback chat node.
 *
 * NOTE: this service decides the plan only. It never resolves or calls the
 * per-capability execution models (the migration principle).
 */
final readonly class TaskPlanner
{
    /**
     * Completion budget for the planning call.
     *
     * A plan is bigger than a classification — several nodes, each with
     * inputs, params and scoped instruction text — and the PLAN binding falls
     * back to the SORT model, which is routinely a reasoning model that burns
     * the same budget on thinking tokens first. A cap that runs out mid-object
     * makes {@see decodeJson()} return null and degrades the turn to a
     * single-`chat` fallback, so a genuine combo request ("write X and read it
     * as MP3") silently loses its second step. The headroom is a cap, not a
     * spend.
     */
    private const PLANNING_MAX_TOKENS = 3000;

    /**
     * Second budget used only when the first plan JSON was cut off. Thinking
     * models spend the first budget before the object starts (#2264).
     */
    private const PLANNING_RETRY_MAX_TOKENS = 8000;

    public function __construct(
        private AiFacade $aiFacade,
        private PromptRepository $promptRepository,
        private ModelConfigService $modelConfigService,
        private TaskPlanValidator $validator,
        private LoggerInterface $logger,
        private UserRepository $userRepository,
        private TimeContextBuilder $timeContextBuilder,
        private SkillCatalog $skillCatalog,
        private PromptService $promptService,
        private RateLimitService $rateLimitService,
        private StructuredOutputConfig $structuredOutputConfig,
        private ?PlannerChannelList $channelList = null,
        private ?SelfAwareConfig $selfAwareConfig = null,
        private ?OfficePdfRoutingDecorator $officePdfRouting = null,
        private JsonResponseDecoder $jsonDecoder = new JsonResponseDecoder(),
        private ?AttachmentDigest $attachmentDigest = null,
        private ?ConversationFileCatalog $conversationFiles = null,
    ) {
    }

    /**
     * Produce a task plan for the given message. Never throws — always returns a
     * usable plan (real or single-`chat` fallback).
     *
     * @param array<int, Message>  $conversationHistory oldest-first thread
     * @param array<string, mixed> $options             request context (e.g. client_country) used to resolve the user's local time
     */
    public function plan(Message $message, array $conversationHistory = [], ?int $userId = null, array $options = []): TaskPlanResult
    {
        $language = $message->getLanguage() ?: 'en';
        $allowed = $this->allowedCapabilitiesFromOptions($options);
        $adjustTopic = $this->topicForPlanAdjust($message, $options);
        $promptRow = $this->promptRepository->findByTopic('tools:plan', 0);
        if (!$promptRow) {
            $this->logger->warning('TaskPlanner: tools:plan prompt missing, falling back to single chat');

            return $this->fallback($language, ['tools:plan prompt missing'], message: $message, userId: $userId, allowed: $allowed, topic: $adjustTopic);
        }

        $modelId = $this->modelConfigService->getDefaultModel('PLAN', $userId)
            ?? $this->modelConfigService->getDefaultModel('SORT', $userId);
        $provider = $modelId ? $this->modelConfigService->getProviderForModel($modelId) : null;
        $modelName = $modelId ? $this->modelConfigService->getModelName($modelId) : null;

        $systemPrompt = $this->buildSystemPrompt($promptRow->getPrompt(), $userId, $message, $options);
        $turnContext = TurnContextBlock::render([
            $this->timeContextBlock($message, $options),
            $this->conversationFilePlannerHint($message, $conversationHistory, $options),
        ]);
        $messages = $this->buildMessages($systemPrompt, $message, $conversationHistory, $turnContext);

        try {
            $aiOptions = [
                'provider' => $provider,
                'model' => $modelName,
                'temperature' => 0.1,
                'max_tokens' => self::PLANNING_MAX_TOKENS,
                'caller_meters' => true,
            ] + PromptCacheKey::optionForChatStep($message->getChatId(), PromptCacheKey::STEP_PLAN);

            if ($this->structuredOutputConfig->isEnabled($userId)) {
                $aiOptions['structured_output'] = TaskPlanSchema::build();
            }

            $response = $this->aiFacade->chat($messages, $userId, $aiOptions);
            $raw = (string) ($response['content'] ?? '');

            // The planner call is a billable LLM request like the sorter's —
            // record it so DAG turns don't get their routing tokens for free.
            // Never let a recording hiccup break planning.
            $planningUsage = $this->recordPlanningUsage($userId, $modelId, $response);
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanner: planner model call failed, falling back', [
                'error' => $e->getMessage(),
            ]);

            return $this->fallback($language, ['planner model call failed: '.$e->getMessage()], $modelId, message: $message, userId: $userId, allowed: $allowed, topic: $adjustTopic);
        }

        $decoded = $this->decodeJson($raw);
        if (null === $decoded && $this->plannerOutputWasCut($raw, $response)) {
            $retried = $this->retryCutOffPlan($messages, $userId, $modelId, $aiOptions);
            if (null !== $retried) {
                $decoded = $retried['decoded'];
                $raw = $retried['raw'];
                if (null !== $retried['planningUsage']) {
                    $planningUsage = $this->combinePlanningUsage($planningUsage, $retried['planningUsage']);
                }
            }
        }
        if (null === $decoded) {
            return $this->fallback($language, ['planner output was not valid JSON'], $modelId, $raw, $planningUsage, $message, $userId, $allowed, $adjustTopic);
        }

        $decoded = $this->withInferredDependencies($decoded);
        $decoded = $this->skillCatalog->adjustPlan($decoded, (string) $message->getText(), $userId, $allowed, $adjustTopic, $message, $conversationHistory);
        $decoded = (new ImageFileWorkArbitration())->adjust($decoded, $message, $allowed);
        $decoded = (new AttachedDocumentPlan())->adjust($decoded, $message);
        $decoded = (new RawReadReply())->adjust($decoded, (string) $message->getText(), $allowed, $adjustTopic);
        $decoded = IncognitoPlanSteps::withoutQuestions($decoded, $options);
        $errors = $this->validator->validate($decoded, $allowed);
        if ([] !== $errors) {
            $this->logger->info('TaskPlanner: plan failed validation, falling back', [
                'errors' => $errors,
            ]);

            return $this->fallback($language, $errors, $modelId, $raw, $planningUsage, $message, $userId, $allowed, $adjustTopic);
        }

        try {
            /** @var array<string, mixed> $decoded */
            $plan = TaskPlan::fromArray($decoded, $this->validator, $allowed);
        } catch (\Throwable $e) {
            return $this->fallback($language, ['plan build failed: '.$e->getMessage()], $modelId, $raw, $planningUsage, $message, $userId, $allowed, $adjustTopic);
        }

        return new TaskPlanResult(
            $plan,
            fallback: false,
            modelId: $modelId,
            rawResponse: $raw,
            errors: [],
            planningUsage: $planningUsage,
        );
    }

    /**
     * A node that reads `$nX.text` but forgot to list nX in depends_on
     * may be scheduled before nX and answer from an empty reference.
     * Complete the edges from the references themselves (#mcp-handover).
     *
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    private function withInferredDependencies(array $decoded): array
    {
        $repaired = TaskPlanNormalizer::missingDependencies($decoded);
        if ([] === $repaired) {
            return $decoded;
        }
        $this->logger->info('TaskPlanner: inferred missing depends_on edges from $nX references', [
            'added' => $repaired,
        ]);

        return TaskPlanNormalizer::inferDependencies($decoded);
    }

    /**
     * Record token usage of the planner call (BACTION=PLANNING). Mirrors
     * MessageSorter::recordSortingUsage — never throws, best-effort.
     *
     * @param array<string, mixed> $response
     *
     * @return array{promptTokens: int, completionTokens: int, totalTokens: int, cost: string, modelKey: string, kind: string}|null
     */
    private function recordPlanningUsage(?int $userId, ?int $modelId, array $response): ?array
    {
        if (null === $userId || $userId <= 0) {
            return null;
        }

        try {
            $user = $this->userRepository->find($userId);
            if (null === $user) {
                return null;
            }

            $recorded = \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, 'PLANNING', [
                'usage' => $response['usage'] ?? [],
                'model_id' => $modelId,
                'provider' => $response['provider'] ?? '',
                'model' => $response['model'] ?? '',
                'input_text' => '',
                'response_text' => $response['content'] ?? '',
            ]);

            return $recorded->toMessageUsage(
                $response['provider'] ?? null,
                $response['model'] ?? null,
                'PLANNING',
            );
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanner: failed to record planning usage', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
            ]);

            return null;
        }
    }

    /**
     * @param list<string>                                                                                                                            $errors
     * @param array{promptTokens: int, completionTokens: int, totalTokens: int, cost: string, modelKey: string, kind: string, priceKnown?: bool}|null $planningUsage
     * @param list<string>|null                                                                                                                       $allowed
     */
    private function fallback(
        string $language,
        array $errors,
        ?int $modelId = null,
        string $raw = '',
        ?array $planningUsage = null,
        ?Message $message = null,
        ?int $userId = null,
        ?array $allowed = null,
        string $topic = '',
    ): TaskPlanResult {
        $plan = TaskPlan::singleChatPlan($language);
        if (null !== $message) {
            $payload = $this->skillCatalog->adjustPlan(
                $plan->toArray(),
                (string) $message->getText(),
                $userId,
                $allowed,
                '' !== $topic ? $topic : (string) $message->getTopic(),
            );
            try {
                $plan = TaskPlan::fromArray($payload, $this->validator, $allowed);
            } catch (\Throwable $e) {
                $this->logger->info('TaskPlanner: repaired plan was not valid, keeping the chat fallback', [
                    'error' => $e->getMessage(),
                ]);
                $plan = TaskPlan::singleChatPlan($language);
            }
        }

        return new TaskPlanResult(
            $plan,
            fallback: true,
            modelId: $modelId,
            rawResponse: $raw,
            errors: $errors,
            planningUsage: $planningUsage,
        );
    }

    /**
     * Render a planner prompt template the same way the live planner does
     * ([CAPABILITYLIST]/[CHANNELLIST]/[DYNAMICLIST]/[KEYLIST] substitution). Exposed so the
     * admin config UI can show an accurate preview of what the model receives.
     */
    public function renderSystemPrompt(string $template, ?int $userId): string
    {
        return $this->buildSystemPrompt($template, $userId);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function buildSystemPrompt(string $template, ?int $userId, ?Message $message = null, array $options = []): string
    {
        $topics = $this->promptRepository->getAllTopics(0, $userId, excludeTools: true);
        $topicsWithDesc = $this->promptRepository->getTopicsWithDescriptions(0, '', $userId, excludeTools: true);
        if (null !== $this->selfAwareConfig && !$this->selfAwareConfig->isEnabled($userId)) {
            $topics = array_values(array_filter(
                $topics,
                static fn (string $topic): bool => SelfAwareConfig::ROUTABLE_TOPIC !== $topic,
            ));
            $topicsWithDesc = array_values(array_filter(
                $topicsWithDesc,
                static fn (array $item): bool => SelfAwareConfig::ROUTABLE_TOPIC !== ($item['topic'] ?? ''),
            ));
        }

        // Catalog-lite (release 4.0): the capability list is assembled from the
        // SkillDescriptors the runners declare — one source of truth per block.
        // Dynamic blocks (mcp_fetch) additionally receive the resolved routing
        // topic + its metadata so per-prompt gates (`tool_mcp`) decide whether
        // their sub-catalog is injected at all (plan 09 §3.2).
        $turn = null === $message ? [] : ['message_text' => (string) $message->getText(), 'message' => $message];
        $catalogContext = $this->catalogContext($userId, $options, $message?->getText());
        $capabilityList = $this->skillCatalog->renderCapabilityList($userId, $catalogContext + $turn);

        if (null !== $this->officePdfRouting) {
            $topicsWithDesc = $this->officePdfRouting->decorateTopics($topicsWithDesc);
        }

        $dynamicList = [];
        foreach ($topicsWithDesc as $item) {
            $dynamicList[] = "- \"{$item['topic']}\": {$item['description']}";
        }

        $keyList = implode(' | ', array_map(static fn (string $t): string => '"'.$t.'"', $topics));

        $channelList = $this->channelList?->render($userId) ?? '(none)';

        $text = str_replace('[CAPABILITYLIST]', $capabilityList, $template);
        $text = str_replace('[CHANNELLIST]', $channelList, $text);
        $text = str_replace('[DYNAMICLIST]', implode("\n", $dynamicList), $text);
        $text = str_replace('[KEYLIST]', $keyList, $text);
        if (null !== $this->officePdfRouting) {
            $text = $this->officePdfRouting->decoratePrompt($text);
        }

        // The template's rules name web_search; in a project chat that did not
        // ask for the web, the plan is told to leave it out.
        $filesFirst = isset($catalogContext['hiddenCapabilities']) ? "\n\n".ProjectFilesFirst::PLANNER_NOTE : '';

        return $text."\n\n".PlannerRequestRule::forSystemPrompt().PlannerTimeRules::forSystemPrompt().TurnContextBlock::systemRule().$this->assistantInstructionBlock($options).$filesFirst;
    }

    /**
     * The assistant's own instructions, so a planned file can follow a template
     * that exists only there. They do not add a capability the list omitted.
     *
     * @param array<string, mixed> $options
     */
    private function assistantInstructionBlock(array $options): string
    {
        $profile = $options['runtime_profile'] ?? null;
        if (!$profile instanceof RuntimeProfile) {
            $classification = is_array($options['classification'] ?? null) ? $options['classification'] : [];
            $profile = $classification['runtime_profile'] ?? null;
        }
        $instructions = AssistantPlanLimits::instructions($profile instanceof RuntimeProfile ? $profile : null);
        if (null === $instructions) {
            return '';
        }

        return "\n\n## Assistant instructions\n"
            ."Follow these when choosing steps and when writing a file. They do not add a capability that is absent from the list above.\n\n"
            .$instructions;
    }

    /**
     * @param array<int, Message>  $conversationHistory
     * @param array<string, mixed> $options
     */
    private function conversationFilePlannerHint(Message $message, array $conversationHistory, array $options): string
    {
        if (null === $this->conversationFiles) {
            return '';
        }

        $catalog = $this->conversationFiles->build($message, $conversationHistory);
        if (SpokenInput::isMarked($message)) {
            $spokenText = trim($message->getText());
            $messageId = $message->getId();
            $catalog = array_values(array_filter(
                $catalog,
                static function (ConversationFile $file) use ($spokenText, $messageId): bool {
                    // ConversationFile labels .webm as video. Browser voice
                    // notes are audio, same as FileTypeResolver / SpokenInput.
                    $category = FileTypeResolver::resolveCategory('', $file->displayName, $file->relativePath);
                    if (FileCategory::Audio !== $category || $file->messageId !== $messageId) {
                        return true;
                    }

                    return trim($file->extractedText) !== $spokenText;
                },
            ));
        }

        // Where several people write, nobody's own library is named.
        $library = empty($options[SharedChats::TURN_OPTION]) ? $this->conversationFiles->renderLibraryMentions($message, $catalog) : '';
        $block = $this->conversationFiles->renderInventoryBlock($catalog);
        if ('' === $block) {
            return $library;
        }

        return $library.$block.'If the user asks about a file listed above, plan a file_analysis or rag_query step even when this turn has no new attachment. When they want file work on one of those files, set code_run params.inputFileNames to its quoted name. A follow-up that changes what a listed image shows (pose, subjects, style, background, text painted into the scene) is image_generation, never code_run. Pixel-exact stamp/crop/resize of an unchanged picture stays code_run. Do not invent an id, and do not turn on the shared workspace only because the file is listed here.'."\n";
    }

    /**
     * Render context for dynamic skill blocks: the turn's resolved routing
     * topic (from the classification the executor forwards in the options)
     * and that topic's BPROMPTMETA map. Failures degrade to an empty context
     * — a metadata hiccup must never break planning.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function catalogContext(?int $userId, array $options, ?string $messageText = null): array
    {
        $context = $this->topicCatalogContext($userId, $options);
        $classification = is_array($options['classification'] ?? null) ? $options['classification'] : [];
        if (ProjectFilesFirst::holds($options, $classification, $messageText)) {
            $context['hiddenCapabilities'] = [Capability::WebSearch->value];
        }
        if (true === ($options['saved_task'] ?? false)) {
            $context['saved_task'] = true;
        }

        return $context;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function topicCatalogContext(?int $userId, array $options): array
    {
        $classification = is_array($options['classification'] ?? null) ? $options['classification'] : [];
        $topic = is_string($classification['topic'] ?? null) ? $classification['topic'] : '';
        if ('' === $topic) {
            $allowed = $this->allowedCapabilitiesFromOptions($options);

            return null !== $allowed ? ['allowedCapabilities' => $allowed] : [];
        }

        $topicMetadata = [];
        try {
            $promptData = $this->promptService->getPromptWithMetadata($topic, $userId ?? 0);
            if (null !== $promptData && is_array($promptData['metadata'] ?? null)) {
                $topicMetadata = $promptData['metadata'];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanner: failed to resolve topic metadata for the skill catalog (ignored)', [
                'topic' => $topic,
                'error' => $e->getMessage(),
            ]);
        }

        $context = ['topic' => $topic, 'topic_metadata' => $topicMetadata];
        $profile = $options['runtime_profile'] ?? null;
        if (!$profile instanceof RuntimeProfile) {
            $profile = $classification['runtime_profile'] ?? null;
        }
        if ($profile instanceof RuntimeProfile) {
            $context['runtime_profile'] = $profile;
        }
        $allowed = $this->allowedCapabilitiesFromOptions($options);
        if (null !== $allowed) {
            $context['allowedCapabilities'] = $allowed;
        }

        return $context;
    }

    /**
     * The topic a plan adjuster may gate on. A new chat message still carries
     * the placeholder `CHAT` when planning runs; the classified topic is the
     * one that owns the tool flags.
     *
     * @param array<string, mixed> $options
     */
    private function topicForPlanAdjust(Message $message, array $options): string
    {
        $topic = $message->getTopic();
        if (!$this->isPlaceholderTopic($topic)) {
            return $topic;
        }
        $classification = is_array($options['classification'] ?? null) ? $options['classification'] : [];
        $classified = $classification['topic'] ?? null;
        if (is_string($classified) && !$this->isPlaceholderTopic($classified)) {
            return $classified;
        }

        return 'general';
    }

    private function isPlaceholderTopic(string $topic): bool
    {
        return '' === $topic || 'unknown' === strtolower($topic) || in_array($topic, ['CHAT', 'CONTINUE'], true);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string>|null
     */
    private function allowedCapabilitiesFromOptions(array $options): ?array
    {
        $profile = $options['runtime_profile'] ?? null;
        if (!$profile instanceof RuntimeProfile) {
            $classification = is_array($options['classification'] ?? null) ? $options['classification'] : [];
            $profile = $classification['runtime_profile'] ?? null;
        }
        if (!$profile instanceof RuntimeProfile) {
            return IncognitoPlanSteps::plannable(null, $options);
        }

        return IncognitoPlanSteps::plannable(AssistantPlanLimits::withoutDisabledTools(
            AssistantSkillGate::filterCapabilities(SkillPolicy::allowedCapabilities($profile), $profile),
            $profile,
        ), $options);
    }

    /**
     * The current time in the USER's local timezone (not the server's) and,
     * when available, when this message was received. The planner uses it to
     * resolve relative dates/times ("tomorrow at 15:00") into the absolute
     * `start`/`timezone` a `calendar_event` node needs ({@see PlannerTimeRules}).
     * It rides in the turn context of the current message: in the system
     * prompt the minute clock broke the cached prefix on every call.
     *
     * Timezone resolution is delegated to {@see TimeContextBuilder} — the SAME
     * profile→country→server fallback the chat handler uses — so a UTC server
     * no longer makes the planner emit UTC wall-clock times for a user in, say,
     * Europe/Berlin (which previously surfaced as a 2-hour-off meeting invite).
     *
     * @param array<string, mixed> $options
     */
    private function timeContextBlock(?Message $message, array $options = []): string
    {
        [$userTimezone, $country] = $this->resolveTimeSignals($message, $options);

        $lines = [trim($this->timeContextBuilder->build($userTimezone, $country))];

        if (null !== $message) {
            $received = $message->getDateTime();
            if ('' !== $received) {
                $lines[] = '- This message was received at (raw server stamp): '.$received.'.';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Resolve the two timezone signals the {@see TimeContextBuilder} needs: the
     * user's stored IANA timezone (profile, authoritative) and the approximate
     * Cloudflare country. Mirrors {@see \App\Service\Prompt\ChatSystemPromptBuilder::timeContext()}.
     *
     * @param array<string, mixed> $options
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveTimeSignals(?Message $message, array $options): array
    {
        $userTimezone = null;
        $userId = null === $message ? null : Message::personOf($message);
        if (null !== $userId && $userId > 0) {
            $details = $this->userRepository->find($userId)?->getUserDetails() ?? [];
            $tz = $details['timezone'] ?? null;
            $userTimezone = is_string($tz) && '' !== trim($tz) ? trim($tz) : null;
        }

        $country = $options['client_country'] ?? null;

        return [$userTimezone, is_string($country) ? $country : null];
    }

    /**
     * The thread replays stored text only, escaped like the chat's, so the
     * next call repeats it byte for byte. The turn context goes in front of
     * the current message alone and is never replayed.
     *
     * @param array<int, Message> $conversationHistory
     *
     * @return list<array{role: string, content: string}>
     */
    private function buildMessages(string $systemPrompt, Message $message, array $conversationHistory, string $turnContext): array
    {
        $messages = [['role' => 'system', 'content' => $systemPrompt]];

        foreach ($conversationHistory as $msg) {
            if ('IN' === $msg->getDirection()) {
                $text = (string) $msg->getText();
                if ($msg->getFileText()) {
                    $text .= ' [file: '.$msg->getFileType().' — '.substr((string) $msg->getFileText(), 0, 200).']';
                }
                $messages[] = ['role' => 'user', 'content' => TurnContextBlock::escape($text)];
            } elseif ('OUT' === $msg->getDirection()) {
                $messages[] = ['role' => 'assistant', 'content' => TurnContextBlock::escape(substr((string) $msg->getText(), 0, 200))];
            }
        }

        $messages[] = ['role' => 'user', 'content' => TurnContextBlock::prependTo($this->buildCurrentMessageJson($message), $turnContext)];

        return $messages;
    }

    /**
     * BFILETEXT is the ROUTING view of the attachment (verbatim for ordinary
     * files, a structural digest for large ones — see AttachmentDigest). The
     * planner only needs to know what the file is to pick capabilities; the
     * full text overflowed the PLAN/SORT model on large spreadsheets and
     * degraded every such turn to the single-`chat` fallback plan.
     */
    private function buildCurrentMessageJson(Message $message): string
    {
        $fileText = $message->getFileText() ?: '';
        // The spoken transcript is already BTEXT. Leaving it in BFILETEXT
        // makes the planner treat the voice note as an attachment.
        if (
            SpokenInput::isLegacySpokenAudio($message)
            || (SpokenInput::isMarked($message) && trim($fileText) === trim($message->getText()))
        ) {
            $fileText = '';
        }
        if ('' !== $fileText) {
            $digest = $this->attachmentDigest ?? new AttachmentDigest(new TokenEstimator());
            $fileText = $digest->forRoutingWithConfig($fileText, Message::personOf($message), $message->getFileType());
        }

        $data = [
            'BTEXT' => $message->getText(),
            'BLANG' => $message->getLanguage() ?: 'en',
            'BFILETEXT' => $fileText,
        ];

        $attached = [];
        foreach ($message->getFiles() as $file) {
            // The transcript is the user's message. Offering the audio file
            // makes the planner treat the turn as a file task.
            if (SpokenInput::isSpokenAudio($message, $file)) {
                continue;
            }
            $attached[] = $file->getFileType() ?: $file->getFileMime();
        }
        if ([] !== $attached) {
            $data['BATTACHED_FILES'] = implode(', ', $attached);
            $data['BATTACHED_COUNT'] = count($attached);
        } elseif (
            $message->getFile() > 0
            && 0 === $message->getFiles()->count()
            && !SpokenInput::isLegacySpokenAudio($message)
        ) {
            // File rows were already considered above. Falling through after a
            // spoken recording was skipped would advertise it again, including
            // a .webm voice note whose legacy type is still set.
            $data['BATTACHED_FILES'] = (string) $message->getFileType();
            $data['BATTACHED_COUNT'] = 1;
        }

        return json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $raw): ?array
    {
        return $this->jsonDecoder->decode($raw)->data;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function plannerOutputWasCut(string $raw, array $response): bool
    {
        $finish = is_string($response['finish_reason'] ?? null) ? $response['finish_reason'] : null;

        return VisibleAnswer::isUnusable($raw, $finish)
            || VisibleAnswer::isCutJson(VisibleAnswer::withoutReasoning($raw));
    }

    /**
     * One more planning call with thinking disabled and a larger completion
     * budget. A gateway that rejects the flag throws; the caller keeps the
     * single-chat fallback.
     *
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed>                       $aiOptions
     *
     * @return array{decoded: array<string, mixed>, raw: string, planningUsage: array{promptTokens: int, completionTokens: int, totalTokens: int, cost: string, modelKey: string, kind: string}|null}|null
     */
    private function retryCutOffPlan(array $messages, ?int $userId, ?int $modelId, array $aiOptions): ?array
    {
        $this->logger->info('TaskPlanner: planner JSON was cut off, retrying without thinking', [
            'model_id' => $modelId,
        ]);

        $aiOptions['max_tokens'] = self::PLANNING_RETRY_MAX_TOKENS;
        $aiOptions['disable_thinking'] = true;

        try {
            $response = $this->aiFacade->chat($messages, $userId, $aiOptions);
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanner: truncated-plan retry failed', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $raw = (string) ($response['content'] ?? '');
        $decoded = $this->decodeJson($raw);
        if (null === $decoded) {
            return null;
        }

        return [
            'decoded' => $decoded,
            'raw' => $raw,
            'planningUsage' => $this->recordPlanningUsage($userId, $modelId, $response),
        ];
    }

    /**
     * The retry is a second billed call. The message badge stores one planning
     * entry, so both attempts have to be added together or the first call's
     * tokens and cost disappear from history.
     *
     * @param array{promptTokens: int, completionTokens: int, totalTokens: int, cost: string, modelKey: string, kind: string}|null $first
     * @param array{promptTokens: int, completionTokens: int, totalTokens: int, cost: string, modelKey: string, kind: string}      $second
     *
     * @return array{promptTokens: int, completionTokens: int, totalTokens: int, cost: string, modelKey: string, kind: string}
     */
    private function combinePlanningUsage(?array $first, array $second): array
    {
        if (null === $first) {
            return $second;
        }

        return [
            'promptTokens' => $first['promptTokens'] + $second['promptTokens'],
            'completionTokens' => $first['completionTokens'] + $second['completionTokens'],
            'totalTokens' => $first['totalTokens'] + $second['totalTokens'],
            'cost' => bcadd($first['cost'], $second['cost'], 6),
            'modelKey' => '' !== $second['modelKey'] ? $second['modelKey'] : $first['modelKey'],
            'kind' => $first['kind'],
        ];
    }
}
