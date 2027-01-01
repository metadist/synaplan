<?php

declare(strict_types=1);

namespace App\AI\Messages;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\TurnCredentialResolver;
use App\AI\Credential\UserProviderKeyResolver;
use App\AI\Messages\Tools\GatewayRunInterrupted;
use App\AI\Messages\Tools\GatewayRunPayer;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\GatewayToolLoop;
use App\AI\Messages\Tools\WebFetchPolicy;
use App\AI\Messages\Translator\AnthropicPassthroughTranslator;
use App\AI\Messages\Vision\VisionPolicy;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Stream\StreamTextCapture;
use App\Entity\Model;
use App\Entity\User;
use App\Message\SummarizeApiSessionCommand;
use App\Model\ModelCatalog;
use App\Repository\ModelRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\AgentRuntimeResolver;
use App\Service\Api\GatewayErrorMapper;
use App\Service\Api\RequestFields;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Desktop\DesktopAgentConfig;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use App\Service\Runtime\RuntimeProfile;
use App\Service\Vision\VisionModelResolver;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Orchestrates a Messages API request: feature flag, budget, model resolve,
 * credential resolve, optional body mutation, translator dispatch, metering.
 *
 * The server-side tool loop (MCP tools plus Synaplan's built-in web search) and
 * context injection are gated by config flags (default off). Image blocks pass
 * through {@see VisionPolicy} first, which enforces the operator's vision
 * settings and resolves the image detail the translators forward.
 *
 * @phpstan-type GatewaySuccess array{
 *     ok: true,
 *     stream: bool,
 *     status: int,
 *     headers: array<string, string>,
 *     body: array<string, mixed>|string|null,
 *     raw_stream: bool,
 *     usage: MessagesUsage,
 *     key_source: 'user'|'operator',
 *     resolved: array{
 *         provider: string,
 *         providerModelId: string,
 *         displayModel: string,
 *         model_id: int,
 *         requested: string,
 *         aliased_from: string|null
 *     },
 *     budget: array<string, mixed>,
 *     session_id: string|null,
 *     session_key: string,
 *     session_client: string,
 *     body_mutated: bool,
 *     request_body: array<string, mixed>,
 *     translator_context: array<string, mixed>,
 *     tool_loop: bool,
 *     tool_catalog: array{
 *         tools: list<array{name: string, description: string, input_schema: array<string, mixed>}>,
 *         dispatch: array<string, array{kind: string, serverId: int, tool: string, annotations: array<string, mixed>}>,
 *         web_search: string
 *     }|null,
 *     replaced_server_tools: list<string>,
 *     web_search: string,
 *     web_fetch: string,
 *     vision: array{
 *         handling: string,
 *         mode: string,
 *         detail: string,
 *         images_forwarded: int,
 *         images_omitted: int
 *     },
 *     context_hash: string|null,
 *     debug: bool,
 *     activity?: bool
 * }
 * @phpstan-type GatewayError array{
 *     ok: false,
 *     status: int,
 *     error_type: string,
 *     message: string,
 *     headers?: array<string, string>
 * }
 */
final class MessagesGateway
{
    private const BUDGET_NOTICE_CACHE_PREFIX = 'messages_gateway_budget_notice_';
    private const BUDGET_NOTICE_TTL = 7200;

    private ?AiCallPipeline $pipeline = null;

    /**
     * Plans allowed to use a BYO provider key through the gateway. BYO calls
     * are metered at zero cost (the user pays the provider directly), so a
     * paid plan is the entry requirement instead of the cost budget. Enforced
     * through {@see PremiumFeatureGate}, so an install without billing lets
     * everyone bring their own key.
     */
    public const BYO_ALLOWED_LEVELS = PremiumFeatureGate::PAID_LEVELS;

    /**
     * @param iterable<MessagesTranslatorInterface> $translators
     */
    public function __construct(
        private readonly MessagesGatewayConfig $config,
        private readonly MessagesModelResolver $modelResolver,
        private readonly ModelRepository $modelRepository,
        private readonly VisionModelResolver $visionModelResolver,
        private readonly UserProviderKeyResolver $keyResolver,
        private readonly RateLimitService $rateLimitService,
        private readonly PremiumFeatureGate $premiumFeatureGate,
        private readonly AnthropicPassthroughTranslator $anthropicPassthrough,
        private readonly GatewayToolCatalog $toolCatalog,
        private readonly GatewayToolLoop $toolLoop,
        private readonly WebFetchPolicy $webFetchPolicy,
        private readonly VisionPolicy $visionPolicy,
        private readonly MessagesContextInjector $contextInjector,
        private readonly CacheItemPoolInterface $cache,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        #[AutowireIterator('app.messages.translator')]
        private readonly iterable $translators = [],
        private readonly ?AgentConfig $agentConfig = null,
        private readonly ?AgentRuntimeResolver $agentRuntimeResolver = null,
        private readonly ?DesktopOmittedModel $desktopOmittedModel = null,
        private readonly ?DesktopAgentConfig $desktopAgentConfig = null,
    ) {
    }

    #[Required]
    public function setPipeline(AiCallPipeline $pipeline): void
    {
        $this->pipeline = $pipeline;
    }

    private function pipeline(): AiCallPipeline
    {
        return $this->pipeline ??= new AiCallPipeline();
    }

    /**
     * @return GatewaySuccess|GatewayError
     */
    public function prepare(Request $request, User $user): array
    {
        $desktopOff = $this->refuseDesktopWhenTurnedOff($request, $user);
        if (null !== $desktopOff) {
            return $desktopOff;
        }

        if (!$this->config->isEnabled($user->getId())) {
            return $this->err(403, 'permission_error', 'Messages gateway is disabled on this Synaplan instance.');
        }

        $rawBody = $request->getContent();
        if (RequestFields::bodyTooLarge($rawBody)) {
            return $this->err(413, 'request_too_large', 'The request body may be at most 50 MB.');
        }
        $decoded = json_decode($rawBody, true);
        if (!\is_array($decoded)) {
            return $this->err(400, 'invalid_request_error', 'Invalid JSON body.');
        }
        $invalid = MessagesRequestRules::refusal($decoded, $request->headers->get('anthropic-beta'));
        if (null !== $invalid) {
            return $this->err(400, 'invalid_request_error', $invalid);
        }

        $rateLimitCheck = $this->rateLimitService->checkLimit($user, 'MESSAGES');
        if (!$rateLimitCheck['allowed']) {
            return $this->err(
                429,
                'rate_limit_error',
                'Rate limit exceeded. Try again later.',
                $this->rateLimitHeaders($rateLimitCheck),
            );
        }

        $budget = $this->rateLimitService->checkCostBudget($user);

        $modelString = isset($decoded['model']) && \is_string($decoded['model']) ? $decoded['model'] : null;
        $selected = null;
        if (null !== $this->desktopOmittedModel && $this->desktopOmittedModel->applies($request, $modelString)) {
            $selected = $this->desktopOmittedModel->selectedModel($user);
        }
        if ($selected instanceof Model) {
            $resolved = $this->modelResolver->resolveSelected($selected);
            $filledOmittedModel = true;
        } else {
            $resolved = $this->modelResolver->resolve($modelString);
            $filledOmittedModel = false;
        }
        if (null === $resolved) {
            return $this->err(404, 'not_found_error', $this->modelResolver->notFoundMessage($modelString, $user->getId()));
        }
        if (!$filledOmittedModel && $this->modelResolver->isOutsideAllowList($user->getId(), $resolved)) {
            return $this->err(403, 'permission_error', $this->modelResolver->refusalMessage($user->getId(), $resolved));
        }

        $requestBody = $decoded;
        $bodyMutated = false;
        if ($filledOmittedModel) {
            $requestBody['model'] = $resolved['providerModelId'];
            $bodyMutated = true;
        }

        // Transport policy first (image cap, detail hint), so the routing
        // decision below sees the images that actually reach the upstream.
        $imagePolicy = $this->visionPolicy->apply($requestBody, $user->getId());
        $requestBody = $imagePolicy['body'];
        if ($imagePolicy['mutated']) {
            $bodyMutated = true;
        }

        $visionRewrite = $this->maybeRewriteForVision($user, $resolved, $requestBody);
        $resolved = $visionRewrite['resolved'];
        $visionHandling = $visionRewrite['vision'];
        if ($visionRewrite['mutated']) {
            $requestBody['model'] = $resolved['providerModelId'];
            $bodyMutated = true;
        }

        $allowOperator = $this->config->allowOperatorKey($user->getId());
        $credential = $this->resolveCredential($resolved['provider'], $user->getId(), $allowOperator);
        if (null === $credential) {
            // A paired computer must not see HTTP 401: the desktop app treats
            // every 401 as "this computer was disconnected" and may drop the
            // key. The computer is still paired; chat has nothing to pay with.
            if (ApiSessionClient::DESKTOP === ApiSessionClient::fromRequest($request)) {
                return $this->err(
                    403,
                    'permission_error',
                    'This computer is still paired, but app chat has no provider key. Ask an admin to allow the instance key under Coding clients, or save your own provider key. Nothing was sent.',
                );
            }

            // 403 permission_error, same as a disabled gateway: Claude Code retries
            // 401 for minutes. The Synaplan key is valid; the provider key is missing.
            return $this->err(
                403,
                'permission_error',
                sprintf(
                    'No API key available for provider `%s`. Save your own key under Manage → Your AI accounts, or ask an admin to allow the server key under Manage → Developer & devices → Coding clients. Nothing was sent.',
                    $resolved['provider'],
                ),
            );
        }

        if ('user' === $credential['source']) {
            // BYO key: metered at zero cost (the user pays the provider), so
            // the Synaplan budget does not apply — a paid plan is required instead.
            if (!$this->premiumFeatureGate->isUnlockedFor($user)) {
                return $this->err(
                    403,
                    'permission_error',
                    'Using your own provider API key requires a paid plan. Upgrade your Synaplan subscription to keep using BYO keys.',
                );
            }
        } elseif (!$budget['allowed']) {
            // Operator key: the install pays the provider, so the user's
            // Synaplan cost budget gates the request.
            return $this->err(
                429,
                'rate_limit_error',
                sprintf(
                    'Synaplan cost budget exceeded (%.2f of %.2f used). Add to your budget in Synaplan, or wait for the next billing period.',
                    (float) $budget['used_cost'],
                    (float) $budget['budget'],
                ),
                $this->budgetHeaders($budget),
            );
        }

        $translator = $this->pickTranslator($resolved['provider']);
        if (null === $translator) {
            return $this->err(
                400,
                'invalid_request_error',
                sprintf(
                    'Provider `%s` cannot be used through the Messages gateway. Use a catalog chat model on Anthropic, Gemini, or an OpenAI-compatible API (OpenAI, Groq, Mistral, xAI, HuggingFace, TrustedTokens, A2Agent, Meta, Cerebras, Perplexity, Ollama, or an admin-registered endpoint), or add a MODEL_ALIASES entry.',
                    $resolved['provider'],
                ),
            );
        }

        $stream = true === ($decoded['stream'] ?? false);

        // Alias rewrite: if the resolved provider model id differs from the
        // requested string, rewrite `model` so the upstream receives a real id.
        if ($resolved['providerModelId'] !== ($decoded['model'] ?? null)) {
            $requestBody['model'] = $resolved['providerModelId'];
            $bodyMutated = true;
        }

        // Anthropic keeps its server tool; other routes get the catalog's executable web_fetch.
        $webFetch = $this->webFetchPolicy->apply(
            $requestBody,
            $resolved['provider'],
            $this->config->webFetchMode($user->getId()),
            AnthropicBetaHeader::forKey($request->headers->get('anthropic-beta'), $credential['source']),
            $this->config->webFetchMaxPerTurn($user->getId()),
        );
        $requestBody = $webFetch['body'];
        if ($webFetch['mutated']) {
            $bodyMutated = true;
        }

        $sessionId = $request->headers->get('x-claude-code-session-id');
        $sessionKey = $this->sessionKey($sessionId, $user, $requestBody);

        $desktop = DesktopTurnOptions::fromRequest($request);
        $profile = $this->resolveDesktopProfile($user, $desktop);

        $toolCatalog = $this->toolCatalog->build($user, $sessionKey, $requestBody, $profile);
        $webSearch = $toolCatalog['web_search'];
        $toolLoop = [] !== $toolCatalog['tools'];
        $replacedServerTools = $this->toolCatalog->replacedServerTools($toolCatalog);
        if ($toolLoop) {
            // Injection happens inside GatewayToolLoop so the catalog is
            // applied once per upstream call; mark body mutated so the
            // raw-body fast path is disabled.
            $bodyMutated = true;
        } else {
            $toolCatalog = null;
            if ([] !== $replacedServerTools) {
                // Web search turned off: there is no loop to run, but the
                // declaration must still not reach the upstream.
                $requestBody = $this->toolLoop->stripServerTools($requestBody, $replacedServerTools);
                $bodyMutated = true;
            }
            $replacedServerTools = [];
        }

        $contextHash = null;
        $contextOverride = $request->headers->get('x-synaplan-context');
        // `x-synaplan-context: off` may narrow the admin switch; `on` cannot widen it.
        $injectContext = $this->config->isContextInjectionEnabled($user->getId());
        // Desktop headers are an explicit per-request pin, not a bypass of
        // CONTEXT_INJECTION_ENABLED. Ambient memories stay behind that flag.
        // An explicit knowledge folder (or recipe folders) still searches RAG
        // when the flag is off — otherwise x-synaplan-rag-group-key is a no-op.
        $explicitFolder = null !== $desktop->ragGroupKey
            || (null !== $profile && [] !== $profile->ragScopes);
        $wantSessionBlock = $injectContext || $explicitFolder;
        if ('off' === strtolower((string) $contextOverride)) {
            $wantSessionBlock = false;
        }
        if ($injectContext || !$desktop->isEmpty()) {
            $injected = $this->contextInjector->inject(
                $requestBody,
                $user,
                $sessionKey,
                $wantSessionBlock ? $contextOverride : 'off',
                $desktop,
                $profile,
                $injectContext && !$desktop->memoriesOff,
            );
            $requestBody = $injected['body'];
            if ($injected['injected']) {
                $bodyMutated = true;
                $contextHash = $injected['hash'];
            }
        }

        $translatorContext = [
            'api_key' => $credential['key'],
            'upstream_url' => $this->config->upstreamUrl(),
            'provider' => $resolved['provider'],
            'provider_model_id' => $resolved['providerModelId'],
            'anthropic_version' => $request->headers->get('anthropic-version'),
            'anthropic_beta' => $webFetch['anthropic_beta'],
            'x_fixture' => $request->headers->get('x-fixture'),
            'raw_body' => $bodyMutated ? null : $rawBody,
            'image_detail' => $imagePolicy['detail'],
            'runtime_profile' => $profile,
        ];

        $headers = array_merge(
            $this->rateLimitHeaders($rateLimitCheck),
            $this->budgetHeaders($budget),
        );

        return [
            'ok' => true,
            'stream' => $stream,
            'status' => 200,
            'headers' => $headers,
            'body' => null,
            'raw_stream' => $translator instanceof AnthropicPassthroughTranslator && !$toolLoop,
            'usage' => new MessagesUsage(),
            'key_source' => $credential['source'],
            'resolved' => $resolved,
            'budget' => $budget,
            'session_id' => $sessionId,
            'session_key' => $sessionKey,
            'session_client' => ApiSessionClient::fromRequest($request),
            'body_mutated' => $bodyMutated,
            'request_body' => $requestBody,
            'translator_context' => $translatorContext,
            'tool_loop' => $toolLoop,
            'tool_catalog' => $toolCatalog,
            'replaced_server_tools' => $replacedServerTools,
            'web_search' => $webSearch,
            'web_fetch' => $webFetch['handling'],
            'vision' => [
                'handling' => $visionHandling,
                'mode' => $imagePolicy['mode'],
                'detail' => $imagePolicy['detail'],
                'images_forwarded' => $imagePolicy['images_forwarded'],
                'images_omitted' => $imagePolicy['images_omitted'],
            ],
            'context_hash' => $contextHash,
            'debug' => '1' === $request->headers->get('x-synaplan-debug'),
        ];
    }

    /**
     * Execute a prepared non-streaming request.
     *
     * @param GatewaySuccess $prepared
     *
     * @return GatewaySuccess|GatewayError
     */
    public function executeComplete(array $prepared, User $user, ?string $requestId = null): array
    {
        $translator = $this->pickTranslator($prepared['resolved']['provider']);
        if (null === $translator) {
            return $this->err(500, 'api_error', 'No translator available.');
        }

        $turnId = 'messages-'.bin2hex(random_bytes(16));
        $pipelined = new PipelineMessagesTranslator($translator, $this->pipeline(), (int) $user->getId(), $prepared['resolved'], $prepared['key_source'], $turnId);

        try {
            if ($prepared['tool_loop'] && null !== $prepared['tool_catalog']) {
                $result = $this->toolLoop->runComplete(
                    $prepared['request_body'],
                    $prepared['translator_context'],
                    $pipelined,
                    $user,
                    $prepared['tool_catalog'],
                    $prepared['replaced_server_tools'],
                    GatewayRunPayer::of($prepared['resolved']['model_id'], $prepared['key_source']),
                );
            } else {
                $result = $pipelined->complete($prepared['request_body'], $prepared['translator_context']);
            }
        } catch (\Throwable $e) {
            $e = $this->billInterrupted($e, $user, $prepared, $turnId);
            $this->logger->error('MessagesGateway: complete failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->getId(),
            ]);
            $error = GatewayErrorMapper::fromThrowable($e, $requestId);

            return $this->err($error->status, $error->anthropicType(), $error->message, $error->headers);
        }

        $status = $result['status'];
        $body = $result['body'];
        $usage = $result['usage'];

        if ($status < 400 && \is_array($body)) {
            $this->recordUsage($user, $prepared, $usage, $body, '', $turnId);
            $this->dispatchSessionSummary($prepared, $user, MessagesResponseText::extract($body));
            $body = $this->maybeAppendBudgetNoticeNonStream($prepared, $body, $usage);
        } elseif ($usage->shouldMeter()) {
            // A round answered an error, or a body that is no JSON, after others were answered and paid for.
            $this->recordUsage($user, $prepared, $usage, null, '', $turnId, true);
        }

        $responseHeaders = $prepared['headers'];
        if ('user' === $prepared['key_source']) {
            $responseHeaders = array_merge($responseHeaders, MessagesResponseText::extractUpstreamRateLimitHeaders($result['headers']));
        }

        return [
            ...$prepared,
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => $body,
            'usage' => $usage,
        ];
    }

    /**
     * @param GatewaySuccess                                                          $prepared
     * @param callable(string|array{event: string, data: array<string, mixed>}): void $emit
     */
    public function executeStream(array $prepared, User $user, callable $emit): MessagesUsage
    {
        $translator = $this->pickTranslator($prepared['resolved']['provider']);
        if (null === $translator) {
            $emit(json_encode([
                'type' => 'error',
                'error' => ['type' => 'api_error', 'message' => 'No translator available.'],
            ], \JSON_THROW_ON_ERROR));

            return new MessagesUsage();
        }

        $turnId = 'messages-'.bin2hex(random_bytes(16));
        $pipelined = new PipelineMessagesTranslator($translator, $this->pipeline(), (int) $user->getId(), $prepared['resolved'], $prepared['key_source'], $turnId);

        $capture = StreamTextCapture::wrapEvents($emit);
        if ($prepared['tool_loop'] && null !== $prepared['tool_catalog']) {
            try {
                $usage = $this->toolLoop->runStream(
                    $prepared['request_body'],
                    $prepared['translator_context'],
                    $pipelined,
                    $user,
                    $prepared['tool_catalog'],
                    $capture,
                    $prepared['replaced_server_tools'],
                    true === ($prepared['activity'] ?? false),
                    GatewayRunPayer::of($prepared['resolved']['model_id'], $prepared['key_source']),
                );
            } catch (GatewayRunInterrupted $interrupted) {
                throw $this->billInterrupted($interrupted, $user, $prepared, $turnId, $capture->text());
            }
        } else {
            $usage = $pipelined->stream($prepared['request_body'], $prepared['translator_context'], $capture);
        }

        if ($usage->shouldMeter()) {
            $this->recordUsage($user, $prepared, $usage, null, $capture->text(), $turnId);
        }

        return $usage;
    }

    /**
     * @param array<string, mixed> $requestBody
     */
    private function sessionKey(?string $sessionId, User $user, array $requestBody): string
    {
        if (null !== $sessionId && '' !== $sessionId) {
            return $sessionId;
        }

        $firstUser = '';
        foreach ($requestBody['messages'] ?? [] as $msg) {
            if (!\is_array($msg) || 'user' !== ($msg['role'] ?? '')) {
                continue;
            }
            $content = $msg['content'] ?? '';
            $firstUser = \is_string($content)
                ? $content
                : (json_encode($content, \JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
            break;
        }

        return hash('sha256', (string) $user->getId().'|'.$firstUser);
    }

    /**
     * Whether a one-time budget notice should be spliced into this response.
     *
     * @param GatewaySuccess $prepared
     */
    public function shouldEmitBudgetNotice(array $prepared, MessagesUsage $usage, ?int $userId = null): bool
    {
        if (!$this->config->isBudgetNoticeEnabled($userId)) {
            return false;
        }

        $budget = $prepared['budget'];
        $budgetAmount = (float) ($budget['budget'] ?? 0);
        if ($budgetAmount <= 0) {
            return false; // unlimited
        }

        $percent = (float) ($budget['percent'] ?? 0);
        if ($percent < 90.0) {
            return false;
        }

        if ('end_turn' !== ($usage->stopReason ?? '')) {
            return false;
        }

        $sessionKey = $prepared['session_id'] ?? null;
        if (null === $sessionKey || '' === $sessionKey) {
            $sessionKey = 'anon-'.$prepared['resolved']['model_id'];
        }

        $item = $this->cache->getItem(self::BUDGET_NOTICE_CACHE_PREFIX.hash('sha256', $sessionKey));
        if ($item->isHit()) {
            return false;
        }

        $item->set(1);
        $item->expiresAfter(self::BUDGET_NOTICE_TTL);
        $this->cache->save($item);

        return true;
    }

    public function budgetNoticeText(array $budget): string
    {
        return sprintf(
            'Synaplan: %.0f%% of your monthly budget used (%.2f of %.2f).',
            (float) ($budget['percent'] ?? 0),
            (float) ($budget['used_cost'] ?? 0),
            (float) ($budget['budget'] ?? 0),
        );
    }

    /**
     * When the turn carries images, either rewrite onto Synaplan's PIC2TEXT /
     * catalog vision model or leave the Anthropic-shaped request on the wire.
     *
     * @param array{
     *     provider: string,
     *     providerModelId: string,
     *     displayModel: string,
     *     model_id: int,
     *     requested: string,
     *     aliased_from: string|null
     * } $resolved
     * @param array<string, mixed> $decoded
     *
     * @return array{
     *     resolved: array{
     *         provider: string,
     *         providerModelId: string,
     *         displayModel: string,
     *         model_id: int,
     *         requested: string,
     *         aliased_from: string|null
     *     },
     *     vision: string,
     *     mutated: bool
     * }
     */
    private function maybeRewriteForVision(User $user, array $resolved, array $decoded): array
    {
        if (!$this->requestHasImages($decoded)) {
            return [
                'resolved' => $resolved,
                'vision' => GatewayToolCatalog::VISION_NONE,
                'mutated' => false,
            ];
        }

        $mode = $this->config->visionMode($user->getId());
        if (\in_array($mode, [MessagesGatewayConfig::VISION_PASSTHROUGH, MessagesGatewayConfig::VISION_OFF], true)) {
            return [
                'resolved' => $resolved,
                'vision' => GatewayToolCatalog::VISION_PASSTHROUGH,
                'mutated' => false,
            ];
        }

        $current = $this->modelRepository->find($resolved['model_id']);
        $supportsVision = $current instanceof Model && $current->hasFeature('vision');
        $wantSynaplan = match ($mode) {
            MessagesGatewayConfig::VISION_SYNAPLAN => true,
            MessagesGatewayConfig::VISION_AUTO => !$supportsVision,
        };

        if (!$wantSynaplan) {
            return [
                'resolved' => $resolved,
                'vision' => GatewayToolCatalog::VISION_PASSTHROUGH,
                'mutated' => false,
            ];
        }

        $visionModel = $this->visionModelResolver->resolve($user->getId());
        if (!$visionModel instanceof Model) {
            $this->logger->info('MessagesGateway: no Synaplan vision model available, funneling images upstream', [
                'user_id' => $user->getId(),
                'mode' => $mode,
            ]);

            return [
                'resolved' => $resolved,
                'vision' => GatewayToolCatalog::VISION_PASSTHROUGH,
                'mutated' => false,
            ];
        }

        // PIC2TEXT rewrite hosts come from the descriptors (`gatewayVisionRewrite`):
        // Claude Code image turns stay on Anthropic, OpenAI or Gemini — never
        // stolen onto Groq / Ollama / other Chat Completions hosts Desktop may
        // use for chat. Read from the shipped catalog: this constructor is
        // frozen in the size ledger and has no room for another injection.
        $provider = ModelCatalog::normalizeProvider($visionModel->getService());
        if (true !== ProviderCatalog::builtIn()->find($provider)?->dialects->gatewayVisionRewrite) {
            $this->logger->info('MessagesGateway: vision model provider not supported by gateway, funneling images upstream', [
                'user_id' => $user->getId(),
                'provider' => $provider,
                'model_id' => $visionModel->getId(),
            ]);

            return [
                'resolved' => $resolved,
                'vision' => GatewayToolCatalog::VISION_PASSTHROUGH,
                'mutated' => false,
            ];
        }

        if ((int) $visionModel->getId() === $resolved['model_id']) {
            return [
                'resolved' => $resolved,
                'vision' => GatewayToolCatalog::VISION_PASSTHROUGH,
                'mutated' => false,
            ];
        }

        $providerModelId = $visionModel->getProviderId() ?: $visionModel->getName();
        $this->logger->info('MessagesGateway: rewriting image turn onto Synaplan vision model', [
            'user_id' => $user->getId(),
            'from_model_id' => $resolved['model_id'],
            'to_model_id' => $visionModel->getId(),
            'provider' => $provider,
            'mode' => $mode,
        ]);

        return [
            'resolved' => [
                'provider' => $provider,
                'providerModelId' => $providerModelId,
                'displayModel' => $providerModelId,
                'model_id' => (int) $visionModel->getId(),
                'requested' => $resolved['requested'],
                'aliased_from' => $resolved['aliased_from'],
            ],
            'vision' => GatewayToolCatalog::VISION_SYNAPLAN,
            'mutated' => true,
        ];
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function requestHasImages(array $decoded): bool
    {
        $messages = $decoded['messages'] ?? null;
        if (!\is_array($messages)) {
            return false;
        }

        foreach ($messages as $message) {
            if (!\is_array($message)) {
                continue;
            }
            $content = $message['content'] ?? null;
            if (!\is_array($content)) {
                continue;
            }
            foreach ($content as $block) {
                if (\is_array($block) && 'image' === ($block['type'] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Paired-desktop chat is part of Synaplan Desktop. When that feature is
     * off, refuse before the gateway check so the sentence does not look like
     * a disabled gateway (the app would replace that with a shorter line that
     * has no next step).
     *
     * @return GatewayError|null
     */
    private function refuseDesktopWhenTurnedOff(Request $request, User $user): ?array
    {
        if (null === $this->desktopAgentConfig) {
            return null;
        }
        if (ApiSessionClient::DESKTOP !== ApiSessionClient::fromRequest($request)) {
            return null;
        }
        if ($this->desktopAgentConfig->isEnabled($user->getId())) {
            return null;
        }

        return $this->err(
            403,
            'permission_error',
            'Synaplan Desktop is turned off on this instance. The app cannot chat, pair, or run tasks until an admin turns it on under Features.',
        );
    }

    /**
     * @return array{key: string, source: 'user'|'operator'}|null
     */
    private function resolveCredential(string $provider, ?int $userId, bool $allowOperator): ?array
    {
        $decision = (new TurnCredentialResolver($this->keyResolver))->forGateway($provider, $userId, $allowOperator);
        if (!$decision->present) {
            return null;
        }

        return ['key' => $decision->key, 'source' => 'user' === $decision->keySource ? 'user' : 'operator'];
    }

    private function pickTranslator(string $provider): ?MessagesTranslatorInterface
    {
        $provider = strtolower($provider);

        // Claude Code / Anthropic must never be captured by a Chat Completions
        // translator, regardless of AutowireIterator order.
        if ($this->anthropicPassthrough->supports($provider)) {
            return $this->anthropicPassthrough;
        }

        foreach ($this->translators as $translator) {
            if ($translator === $this->anthropicPassthrough) {
                continue;
            }
            if ($translator->supports($provider)) {
                return $translator;
            }
        }

        return null;
    }

    /**
     * @param GatewaySuccess            $prepared
     * @param array<string, mixed>|null $responseBody
     */
    private function recordUsage(User $user, array $prepared, MessagesUsage $usage, ?array $responseBody, string $answerText = '', ?string $turnId = null, bool $interrupted = false): void
    {
        $text = null !== $responseBody ? MessagesResponseText::extract($responseBody) : $answerText;
        MessagesUsageRow::write($this->rateLimitService, $this->logger, $user, $prepared['resolved'], $prepared['key_source'], $usage, $this->lastUserText($prepared['request_body']), $text, $turnId, $interrupted);
    }

    /**
     * The rounds a failed run did answer are billed (#4140). The failure goes
     * on as the upstream or the tool raised it.
     *
     * @param GatewaySuccess $prepared
     */
    private function billInterrupted(\Throwable $failure, User $user, array $prepared, string $turnId, string $answerText = ''): \Throwable
    {
        if (!$failure instanceof GatewayRunInterrupted) {
            return $failure;
        }
        $this->recordUsage($user, $prepared, $failure->usage, null, $answerText, $turnId, true);

        return $failure->cause;
    }

    /**
     * Queue the debounced per-session summary refresh (Channels → chat list
     * "what happened over the API" trail). Never blocks or fails the request
     * path; excerpts are capped before entering the queue payload.
     *
     * @param GatewaySuccess $prepared
     */
    public function dispatchSessionSummary(array $prepared, User $user, string $responseText, bool $interrupted = false): void
    {
        if (!$this->config->isSessionSummaryEnabled($user->getId())) {
            return;
        }

        $requestText = ClaudeCodeTurnText::visibleRequest($this->lastUserText($prepared['request_body']));
        if ('' === $requestText) {
            return;
        }

        $cap = ApiSessionSummaryService::EXCERPT_MAX_CHARS;

        try {
            $this->messageBus->dispatch(new SummarizeApiSessionCommand(
                userId: (int) $user->getId(),
                sessionKey: $prepared['session_key'],
                client: $prepared['session_client'],
                model: $prepared['resolved']['displayModel'],
                requestExcerpt: mb_substr($requestText, 0, $cap),
                responseExcerpt: mb_substr($responseText, 0, $cap),
                interrupted: $interrupted,
                summaryModelId: SessionSummaryModel::of($prepared),
                id: SummarizeApiSessionCommand::newId(),
                at: microtime(true),
            ));
        } catch (\Throwable $e) {
            $this->logger->warning('MessagesGateway: session summary dispatch failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->getId(),
            ]);
        }
    }

    /**
     * Pin an Assistant recipe from `x-synaplan-agent-id`. Invalid / flag-off
     * pins are ignored (same as the web stream). The body `model` stays as
     * already resolved — recipe chat keys never replace it (C15).
     */
    private function resolveDesktopProfile(User $user, DesktopTurnOptions $desktop): ?RuntimeProfile
    {
        if (null === $desktop->agentId || null === $this->agentRuntimeResolver || null === $this->agentConfig) {
            return null;
        }
        if (!$this->agentConfig->isEnabled((int) $user->getId())) {
            return null;
        }

        try {
            return $this->agentRuntimeResolver->resolve($desktop->agentId, $user, false, null);
        } catch (\Throwable $e) {
            $this->logger->info('MessagesGateway: desktop agent pin ignored', [
                'agent_id' => $desktop->agentId,
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Last user-turn text of an Anthropic-shaped request body.
     *
     * @param array<string, mixed> $requestBody
     */
    private function lastUserText(array $requestBody): string
    {
        $messages = $requestBody['messages'] ?? [];
        if (!\is_array($messages)) {
            return '';
        }

        return AnthropicContentText::lastHumanRequest($messages);
    }

    /**
     * @param GatewaySuccess       $prepared
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function maybeAppendBudgetNoticeNonStream(array $prepared, array $body, MessagesUsage $usage): array
    {
        $stop = $body['stop_reason'] ?? $usage->stopReason;
        $usageWithStop = new MessagesUsage(
            inputTokens: $usage->inputTokens,
            outputTokens: $usage->outputTokens,
            cacheCreationTokens: $usage->cacheCreationTokens,
            cacheReadTokens: $usage->cacheReadTokens,
            stopReason: \is_string($stop) ? $stop : null,
        );

        if (!$this->shouldEmitBudgetNotice($prepared, $usageWithStop)) {
            return $body;
        }

        return MessagesResponseText::appendBudgetNotice($body, $this->budgetNoticeText($prepared['budget']));
    }

    /**
     * @param array<string, mixed> $rateLimitCheck
     *
     * @return array<string, string>
     */
    private function rateLimitHeaders(array $rateLimitCheck): array
    {
        return [
            'anthropic-ratelimit-requests-remaining' => (string) (int) ($rateLimitCheck['remaining'] ?? 0),
            'anthropic-ratelimit-requests-limit' => (string) (int) ($rateLimitCheck['limit'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $budget
     *
     * @return array<string, string>
     */
    private function budgetHeaders(array $budget): array
    {
        return [
            'x-synaplan-budget-percent' => (string) round((float) ($budget['percent'] ?? 0), 2),
            'x-synaplan-budget-remaining' => (string) ($budget['remaining'] ?? 0),
            'x-synaplan-budget-currency' => 'EUR',
        ];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return GatewayError
     */
    private function err(int $status, string $type, string $message, array $headers = []): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'error_type' => $type,
            'message' => $message,
            'headers' => $headers,
        ];
    }
}
