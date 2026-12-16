<?php

declare(strict_types=1);

namespace App\AI\Messages\Tools;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\Entity\User;
use App\Service\Compute\ComputeRunGrant;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\Runtime\RuntimeProfile;
use App\Service\Tool\Policy\McpToolMeta;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds the set of tools Synaplan executes server-side for one Messages
 * gateway request: the user's MCP tools plus Synaplan's own built-in tools.
 *
 * The snapshot is session-pinned (deterministic order, cached per session) so
 * the upstream prompt prefix stays cacheable across the turns of a session.
 *
 * @phpstan-type GatewayTool array{name: string, description: string, input_schema: array<string, mixed>}
 * @phpstan-type DispatchEntry array{kind: string, serverId: int, tool: string, annotations: array<string, mixed>}
 * @phpstan-type CatalogSnapshot array{tools: list<GatewayTool>, dispatch: array<string, DispatchEntry>, web_search: string}
 */
final readonly class GatewayToolCatalog
{
    public const KIND_MCP = 'mcp';
    public const KIND_NATIVE = 'native';
    public const KIND_CUSTOM = 'custom';

    /** Synaplan executed the search itself. */
    public const WEB_SEARCH_SYNAPLAN = 'synaplan';
    /** The declaration was forwarded untouched for the upstream to run. */
    public const WEB_SEARCH_PASSTHROUGH = 'passthrough';
    /** The declaration was dropped before reaching the upstream. */
    public const WEB_SEARCH_OFF = 'off';
    /** The client never asked for web search. */
    public const WEB_SEARCH_NONE = 'none';

    /** Synaplan rewrote the turn onto a vision-capable catalog model. */
    public const VISION_SYNAPLAN = 'synaplan';
    /** Images left on the wire for the upstream. */
    public const VISION_PASSTHROUGH = 'passthrough';
    /** No image blocks in the request. */
    public const VISION_NONE = 'none';

    private const MCP_CACHE_PREFIX = 'messages_gateway_mcp_catalog_';
    private const MCP_CACHE_TTL = 7200;

    public function __construct(
        private McpToolCatalogAdapter $mcpCatalogAdapter,
        private NativeToolRegistry $nativeTools,
        private AnalyzeImageTool $analyzeImageTool,
        private MessagesGatewayConfig $config,
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger,
        private ?ToolRegistry $toolRegistry = null,
        private ?ToolsConfig $toolsConfig = null,
        private ?CodeExecutionTool $codeExecutionTool = null,
        private ?ComputeRunGrant $computeRunGrant = null,
    ) {
    }

    /**
     * @param array<string, mixed> $requestBody
     *
     * @return CatalogSnapshot
     */
    public function build(User $user, string $sessionKey, array $requestBody, ?RuntimeProfile $assistant = null): array
    {
        $native = $this->nativeTools($user, $requestBody, $assistant);
        $tools = [];
        $dispatch = [];

        foreach ([$this->mcpTools($user, $sessionKey, $requestBody), $this->customTools($user), $native] as $part) {
            foreach ($part['tools'] as $tool) {
                if (isset($dispatch[$tool['name']])) {
                    continue;
                }
                $tools[] = $tool;
                $dispatch[$tool['name']] = $part['dispatch'][$tool['name']];
            }
        }

        return ['tools' => $tools, 'dispatch' => $dispatch, 'web_search' => $native['web_search']];
    }

    /**
     * The built-in tools this install would run server-side, judged without a
     * request in hand: current settings plus what is actually configured.
     *
     * This answers "what does Synaplan execute on my behalf?" for the settings
     * page. A concrete request can still drop one of them — the client may ship
     * a tool of the same name, and web search only runs for a turn that asks for
     * it — so treat this as the ceiling, not a promise.
     *
     * @return list<string>
     */
    public function nativeToolNames(int $userId): array
    {
        $names = [];

        if ($this->runsSynaplanWebSearch($userId)) {
            $names[] = WebSearchTool::NAME;
        }

        if ($this->offersWebFetch($userId)) {
            $names[] = WebFetchTool::NAME;
        }

        if ($this->offersKnowledge($userId)) {
            $names[] = KnowledgeSearchTool::NAME;
            $names[] = ReadDocumentTool::NAME;
        }

        if ($this->offersAnalyzeImage($userId)) {
            $names[] = AnalyzeImageTool::NAME;
        }

        if (null !== $this->codeExecutionTool && $this->codeExecutionTool->isAvailable($userId)) {
            $names[] = CodeExecutionTool::NAME;
        }

        return $names;
    }

    /**
     * Client-declared tool entries the gateway must not forward as-is: the
     * Anthropic `web_search_*` server tool, either because Synaplan answers it
     * itself or because it was explicitly turned off.
     *
     * @param CatalogSnapshot $snapshot
     *
     * @return list<string> dispatch names that replace a server-tool declaration
     */
    public function replacedServerTools(array $snapshot): array
    {
        $replaced = [];
        if (\in_array($snapshot['web_search'], [self::WEB_SEARCH_SYNAPLAN, self::WEB_SEARCH_OFF], true)) {
            $replaced[] = WebSearchTool::NAME;
        }
        if (isset($snapshot['dispatch'][CodeExecutionTool::NAME])) {
            $replaced[] = CodeExecutionTool::NAME;
        }
        if (isset($snapshot['dispatch'][WebFetchTool::NAME])) {
            $replaced[] = WebFetchTool::NAME;
        }

        return $replaced;
    }

    /**
     * @param array<string, mixed> $requestBody
     *
     * @return CatalogSnapshot
     */
    private function mcpTools(User $user, string $sessionKey, array $requestBody): array
    {
        $userId = (int) $user->getId();
        if (!$this->config->isMcpToolsEnabled($userId)) {
            return $this->empty();
        }

        if ($this->hasClientTools($requestBody) && !$this->config->allowMcpToolsWithClientTools($userId)) {
            $this->logger->debug('GatewayToolCatalog: MCP tools skipped (client supplied tools)');

            return $this->empty();
        }

        // The read and act switches are part of the key: a switch turned off
        // holds on the next request, not when the cached catalog expires.
        $kinds = $this->mcpCatalogAdapter->allowedKinds($userId);
        $switches = ($kinds['reads'] ? 'r' : '-').($kinds['acts'] ? 'a' : '-');
        $cacheKey = self::MCP_CACHE_PREFIX.hash('sha256', $sessionKey.':'.$userId.':'.$switches);
        $item = $this->cache->getItem($cacheKey);
        if ($item->isHit()) {
            $cached = $item->get();
            if (\is_array($cached) && isset($cached['tools'], $cached['dispatch'], $cached['web_search'])) {
                /* @var CatalogSnapshot $cached */
                return $cached;
            }
        }

        $includeMutating = null !== $this->toolsConfig
            && $this->toolsConfig->isRegistryEnabled($userId)
            && $this->toolsConfig->isApprovalsEnabled($userId);
        $mcp = $this->mcpCatalogAdapter->toAnthropicTools($userId, includeMutating: $includeMutating);
        if (null !== $this->toolRegistry && null !== $this->toolsConfig && $this->toolsConfig->isRegistryEnabled($userId)) {
            $mcp = $this->mcpFromRegistry($userId, $includeMutating);
        }
        $snapshot = $this->empty();
        foreach ($mcp['tools'] as $tool) {
            $snapshot['tools'][] = $tool;
            $snapshot['dispatch'][$tool['name']] = [
                'kind' => self::KIND_MCP,
                'serverId' => $mcp['dispatch'][$tool['name']]['serverId'],
                'tool' => $mcp['dispatch'][$tool['name']]['tool'],
                'annotations' => $mcp['dispatch'][$tool['name']]['annotations'],
            ];
        }

        $item->set($snapshot);
        $item->expiresAfter(self::MCP_CACHE_TTL);
        $this->cache->save($item);

        return $snapshot;
    }

    /**
     * Resolve configured web search + vision native tools against what this
     * request and this install can actually do.
     *
     * @param array<string, mixed> $requestBody
     *
     * @return CatalogSnapshot
     */
    private function nativeTools(User $user, array $requestBody, ?RuntimeProfile $assistant = null): array
    {
        $snapshot = $this->empty();
        $userId = (int) $user->getId();

        $this->appendWebSearch($snapshot, $userId, $requestBody);
        $this->appendWebFetch($snapshot, $userId, $requestBody);
        $this->appendKnowledge($snapshot, $userId, $requestBody, $assistant);
        $this->appendAnalyzeImage($snapshot, $userId, $requestBody);
        $this->appendCodeExecution($snapshot, $user, $requestBody, $assistant);

        return $snapshot;
    }

    /**
     * Custom HTTP tools the user created under Settings. Independent of the
     * MCP flag — they are not MCP tools (issue #1884).
     *
     * @return CatalogSnapshot
     */
    private function customTools(User $user): array
    {
        $snapshot = $this->empty();
        $userId = (int) $user->getId();
        if (
            null === $this->toolRegistry
            || null === $this->toolsConfig
            || !$this->toolsConfig->isRegistryEnabled($userId)
            || !$this->toolsConfig->isCustomHttpEnabled($userId)
        ) {
            return $snapshot;
        }

        foreach ($this->toolRegistry->forUser($userId) as $descriptor) {
            if (ToolSource::Custom !== $descriptor->source) {
                continue;
            }
            $name = $descriptor->callName();
            if (isset($snapshot['dispatch'][$name])) {
                continue;
            }
            $description = '' !== $descriptor->description ? $descriptor->description : $descriptor->title;
            $snapshot['tools'][] = [
                'name' => $name,
                'description' => $description,
                'input_schema' => $descriptor->inputSchema,
            ];
            $snapshot['dispatch'][$name] = [
                'kind' => self::KIND_CUSTOM,
                'serverId' => 0,
                'tool' => $name,
                'annotations' => [
                    'readOnlyHint' => SideEffect::Read === $descriptor->sideEffect,
                    'toolId' => (int) ($descriptor->meta['toolId'] ?? 0),
                ],
            ];
        }

        return $snapshot;
    }

    /**
     * @param CatalogSnapshot      $snapshot
     * @param array<string, mixed> $requestBody
     */
    private function appendWebSearch(array &$snapshot, int $userId, array $requestBody): void
    {
        $mode = $this->config->webSearchMode($userId);
        $requested = $this->hasServerWebSearchDeclaration($requestBody);

        if ($this->hasClientToolNamed($requestBody, WebSearchTool::NAME)) {
            return;
        }

        if (MessagesGatewayConfig::WEB_SEARCH_OFF === $mode) {
            $snapshot['web_search'] = $requested ? self::WEB_SEARCH_OFF : self::WEB_SEARCH_NONE;

            return;
        }

        if (MessagesGatewayConfig::WEB_SEARCH_PASSTHROUGH === $mode) {
            $snapshot['web_search'] = $requested ? self::WEB_SEARCH_PASSTHROUGH : self::WEB_SEARCH_NONE;

            return;
        }

        $wantSynaplanSearch = MessagesGatewayConfig::WEB_SEARCH_SYNAPLAN === $mode || $requested;
        if (!$wantSynaplanSearch) {
            $snapshot['web_search'] = self::WEB_SEARCH_NONE;

            return;
        }

        if (!$this->runsSynaplanWebSearch($userId)) {
            // No provider to run the search. Leave the Anthropic declaration on
            // the wire so api.anthropic.com can honour it. OpenAI/Gemini
            // translators drop server-tool declarations rather than forwarding
            // an unknown tool shape the provider would reject.
            $this->logger->info('GatewayToolCatalog: no search provider configured, forwarding web search to the upstream', [
                'mode' => $mode,
            ]);
            $snapshot['web_search'] = $requested ? self::WEB_SEARCH_PASSTHROUGH : self::WEB_SEARCH_NONE;

            return;
        }

        $this->addNativeTool($snapshot, $this->nativeTools->webSearch()->declaration(), WebSearchTool::NAME);
        $snapshot['web_search'] = self::WEB_SEARCH_SYNAPLAN;
    }

    /**
     * Offer Synaplan's page reader when this route is not still carrying
     * Anthropic's server tool. `auto` on Anthropic leaves that declaration in
     * the body, so this stays quiet and Anthropic keeps reading the page.
     *
     * @param CatalogSnapshot      $snapshot
     * @param array<string, mixed> $requestBody
     */
    private function appendWebFetch(array &$snapshot, int $userId, array $requestBody): void
    {
        if (!$this->offersWebFetch($userId)) {
            return;
        }
        if ($this->hasClientToolNamed($requestBody, WebFetchTool::NAME)) {
            return;
        }
        if ($this->hasServerWebFetch($requestBody)) {
            return;
        }

        $this->addNativeTool($snapshot, $this->nativeTools->webFetch()->declaration(), WebFetchTool::NAME);
    }

    /**
     * Offer the folder tools only on a turn that already has a pinned folder
     * or an assistant with knowledge scopes, and only for the key kind the
     * setting allows. The first-turn injection stays; these are the next look.
     *
     * @param CatalogSnapshot      $snapshot
     * @param array<string, mixed> $requestBody
     */
    private function appendKnowledge(array &$snapshot, int $userId, array $requestBody, ?RuntimeProfile $assistant): void
    {
        if (!$this->offersKnowledge($userId)) {
            return;
        }
        $search = $this->nativeTools->knowledgeSearch();
        $read = $this->nativeTools->readDocument();
        if (null === $search || null === $read || !$search->isOffered($this->config->knowledgeTools($userId), $assistant, $userId)) {
            return;
        }
        if (!$this->hasClientToolNamed($requestBody, KnowledgeSearchTool::NAME)) {
            $this->addNativeTool($snapshot, $search->declaration(), KnowledgeSearchTool::NAME);
        }
        if (!$this->hasClientToolNamed($requestBody, ReadDocumentTool::NAME)) {
            $this->addNativeTool($snapshot, $read->declaration(), ReadDocumentTool::NAME);
        }
    }

    /**
     * Offer Synaplan OCR/describe whenever vision is available and the mode is
     * not `off`. Passthrough still offers the tool — it only refuses model rewrite.
     *
     * @param CatalogSnapshot      $snapshot
     * @param array<string, mixed> $requestBody
     */
    private function appendAnalyzeImage(array &$snapshot, int $userId, array $requestBody): void
    {
        if (!$this->offersAnalyzeImage($userId)) {
            return;
        }

        if ($this->hasClientToolNamed($requestBody, AnalyzeImageTool::NAME)) {
            return;
        }

        $this->addNativeTool($snapshot, $this->analyzeImageTool->declaration(), AnalyzeImageTool::NAME);
    }

    /**
     * @param CatalogSnapshot      $snapshot
     * @param array<string, mixed> $requestBody
     */
    private function appendCodeExecution(array &$snapshot, User $user, array $requestBody, ?RuntimeProfile $assistant): void
    {
        if (null === $this->codeExecutionTool || !$this->codeExecutionTool->isAvailable((int) $user->getId())) {
            return;
        }
        if (null === $this->computeRunGrant || !$this->computeRunGrant->allows($user->getId(), $assistant)) {
            return;
        }
        if ($this->hasClientToolNamed($requestBody, CodeExecutionTool::NAME)) {
            return;
        }

        $this->addNativeTool(
            $snapshot,
            $this->codeExecutionTool->declaration(),
            CodeExecutionTool::NAME,
            ['readOnlyHint' => false],
        );
    }

    /**
     * Synaplan answers the client's web search declaration itself: any mode that
     * does not hand the search to the upstream, plus a provider to run it.
     */
    private function runsSynaplanWebSearch(int $userId): bool
    {
        $mode = $this->config->webSearchMode($userId);
        $handledUpstream = [
            MessagesGatewayConfig::WEB_SEARCH_OFF,
            MessagesGatewayConfig::WEB_SEARCH_PASSTHROUGH,
        ];

        return !\in_array($mode, $handledUpstream, true) && $this->nativeTools->webSearch()->isAvailable();
    }

    private function offersWebFetch(int $userId): bool
    {
        return MessagesGatewayConfig::WEB_FETCH_AUTO === $this->config->webFetchMode($userId)
            && $this->config->webFetchMaxPerTurn($userId) > 0;
    }

    private function offersKnowledge(int $userId): bool
    {
        return \in_array($this->config->knowledgeTools($userId), [
            MessagesGatewayConfig::KNOWLEDGE_DESKTOP,
            MessagesGatewayConfig::KNOWLEDGE_ALL,
        ], true);
    }

    private function offersAnalyzeImage(int $userId): bool
    {
        return MessagesGatewayConfig::VISION_OFF !== $this->config->visionMode($userId)
            && $this->analyzeImageTool->isAvailable($userId);
    }

    /**
     * @param CatalogSnapshot                                                              $snapshot
     * @param array{name: string, description: string, input_schema: array<string, mixed>} $declaration
     * @param array<string, mixed>                                                         $annotations
     */
    private function addNativeTool(array &$snapshot, array $declaration, string $name, array $annotations = ['readOnlyHint' => true]): void
    {
        if (isset($snapshot['dispatch'][$name])) {
            return;
        }

        $snapshot['tools'][] = $declaration;
        $snapshot['dispatch'][$name] = [
            'kind' => self::KIND_NATIVE,
            'serverId' => 0,
            'tool' => $name,
            'annotations' => $annotations,
        ];
    }

    /**
     * @param array<string, mixed> $requestBody
     */
    private function hasServerWebSearchDeclaration(array $requestBody): bool
    {
        foreach ($this->clientTools($requestBody) as $tool) {
            if (AnthropicServerTools::isWebSearch($tool)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $requestBody
     */
    private function hasServerWebFetch(array $requestBody): bool
    {
        foreach ($this->clientTools($requestBody) as $tool) {
            if (AnthropicServerTools::isWebFetch($tool)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $requestBody
     */
    private function hasClientTools(array $requestBody): bool
    {
        foreach ($this->clientTools($requestBody) as $tool) {
            if (!AnthropicServerTools::isServerToolDeclaration($tool)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $requestBody
     */
    private function hasClientToolNamed(array $requestBody, string $name): bool
    {
        foreach ($this->clientTools($requestBody) as $tool) {
            if ($name === ($tool['name'] ?? null) && !AnthropicServerTools::isServerToolDeclaration($tool)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $requestBody
     *
     * @return list<array<string, mixed>>
     */
    private function clientTools(array $requestBody): array
    {
        if (!isset($requestBody['tools']) || !\is_array($requestBody['tools'])) {
            return [];
        }

        $tools = [];
        foreach ($requestBody['tools'] as $tool) {
            if (\is_array($tool)) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /**
     * @return array{tools: list<GatewayTool>, dispatch: array<string, array{serverId: int, tool: string, annotations: array<string, mixed>}>}
     */
    private function mcpFromRegistry(int $userId, bool $includeMutating): array
    {
        $tools = [];
        $dispatch = [];
        foreach ($this->toolRegistry?->forUser($userId) ?? [] as $descriptor) {
            if (ToolSource::Mcp !== $descriptor->source) {
                continue;
            }
            if (!$includeMutating && SideEffect::Read !== $descriptor->sideEffect) {
                continue;
            }
            if (PolicyOutcome::Block->value === ($descriptor->meta[McpToolMeta::CONNECTION_OUTCOME] ?? null)) {
                continue;
            }
            $name = $descriptor->callName();
            $serverId = (int) ($descriptor->meta['serverId'] ?? 0);
            $tool = is_string($descriptor->meta['tool'] ?? null) ? $descriptor->meta['tool'] : $descriptor->title;
            $annotations = is_array($descriptor->meta['annotations'] ?? null) ? $descriptor->meta['annotations'] : [];
            $tools[] = [
                'name' => $name,
                'description' => $descriptor->description,
                'input_schema' => $descriptor->inputSchema,
            ];
            $dispatch[$name] = [
                'serverId' => $serverId,
                'tool' => $tool,
                'annotations' => $annotations,
            ];
        }

        return ['tools' => $tools, 'dispatch' => $dispatch];
    }

    /**
     * @return CatalogSnapshot
     */
    private function empty(): array
    {
        return ['tools' => [], 'dispatch' => [], 'web_search' => self::WEB_SEARCH_NONE];
    }
}
