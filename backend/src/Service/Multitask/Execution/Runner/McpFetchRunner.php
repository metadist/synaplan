<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\AI\Provider\ConnectedSystemSortVote;
use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpArgumentCheck;
use App\Service\Mcp\McpArgumentSchema;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpFetchArguments;
use App\Service\Mcp\McpToolAnnotations;
use App\Service\Mcp\McpToolPrompt;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Notion\NotionImageAttach;
use App\Service\Mcp\Notion\NotionImagePlan;
use App\Service\Mcp\Notion\NotionReadPlan;
use App\Service\Mcp\Notion\NotionToolHints;
use App\Service\Mcp\Permissions\McpToolPermissions;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Recovery\ToolCallRecovery;
use App\Service\Multitask\Execution\StructuredField;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Prompt\PromptService;
use App\Service\Tool\Execution\GateRequest;
use App\Service\Tool\Execution\McpToolExecutor;
use App\Service\Tool\Execution\ToolCaller;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolInvokerSlot;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * `mcp_fetch` runner — pull data from one of the user's connected external
 * MCP servers inside the DAG (release-4.0 plan 09 §3.2, the customer
 * deliverable; node shape = locked Option A: one generic capability, the
 * server/tool live in `params`, the tool arguments in `inputs.arguments`).
 *
 * The FIRST dynamic skill block: its planner-facing description expands into
 * the per-user tool sub-catalog at plan time (via {@see describe()}'s dynamic
 * note), and only when the matched topic opted in via the `tool_mcp` prompt
 * metadata — a topic without the flag never even shows the planner that MCP
 * tools exist.
 *
 * Gate chain (each re-checked at run time, defense in depth):
 *   MCP.CLIENT_ENABLED (master) → MULTITASK.MCP_FETCH_ENABLED (routing flag)
 *   → topic `tool_mcp` (+ optional `mcp_servers` allowlist) → server owned by
 *   the user + enabled → tool exists on the server → tool not self-declared
 *   mutating (pull-only v1). A hallucinated or stale plan can never reach a
 *   server the topic isn't entitled to.
 */
final readonly class McpFetchRunner implements TaskRunner
{
    /** Cap on the formatted node output (token control, like url_fetch). */
    private const MAX_OUTPUT_CHARS = 12000;
    private const MAX_BLOCKED_NAMES = 10;
    /** Characters of tool schemas the planner reads, over all connections (about 6000 tokens). */
    private const SCHEMA_BUDGET_CHARS = 24000;
    /** How much of the server's error the step that corrects the call reads. */
    private const MAX_TOOL_ERROR_CHARS = 2000;
    /** How much of an earlier call's arguments the planner reads. */
    private const MAX_EARLIER_INPUT_CHARS = 1500;

    private ToolInvokerSlot $toolInvoker;

    private McpToolPermissions $permissions;

    private McpToolPrompt $toolPrompt;

    public function __construct(
        private McpClient $client,
        private McpToolRegistry $toolRegistry,
        private McpServerConfigRepository $servers,
        private McpClientConfig $clientConfig,
        private MultitaskRoutingConfig $routingConfig,
        private PromptService $promptService,
        private LoggerInterface $logger,
        private McpFetchArguments $fetchArguments,
        private NotionImageAttach $images,
        private ?TaskPlanStore $plans = null,
    ) {
        $this->toolInvoker = new ToolInvokerSlot();
        $this->permissions = new McpToolPermissions();
        $this->toolPrompt = new McpToolPrompt();
    }

    #[Required]
    public function setToolInvoker(ToolInvoker $toolInvoker): void
    {
        $this->toolInvoker->set($toolInvoker);
    }

    public function supportedCapabilities(): array
    {
        return [Capability::McpFetch];
    }

    /**
     * @return list<SkillDescriptor>
     */
    public function describe(): array
    {
        return [
            new SkillDescriptor(
                Capability::McpFetch,
                'Pull data from one of the user\'s connected external systems (read-only) before answering. Set params.server_id and params.tool from the connections listed below; pass the tool arguments in inputs.arguments. ONLY use a server/tool listed below — if none fits, do NOT emit mcp_fetch.',
                dynamicNote: fn (?int $userId, array $context): ?string => $this->renderToolSubCatalog($userId, $context),
                enabledFlag: MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED,
                enabledDefault: false,
                requiresDynamicNote: true,
                available: null,
                planAdjuster: fn (array $payload, string $messageText, ?int $userId, ?array $allowed, string $topic): array => $this->adjustNotionPlans($payload, $messageText, $userId, $allowed, $topic),
            ),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        $userId = $context->userId ?? $context->message->getUserId();

        // Flags (defense in depth — the catalog already hid the block).
        if (!$this->clientConfig->isClientEnabled($userId)
            || !$this->routingConfig->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, $userId, false)) {
            return NodeResult::failed('mcp_fetch is disabled');
        }

        $serverId = is_numeric($node->params['server_id'] ?? null) ? (int) $node->params['server_id'] : 0;
        $tool = is_string($node->params['tool'] ?? null) ? trim($node->params['tool']) : '';
        if ($serverId <= 0 || '' === $tool) {
            return NodeResult::failed('mcp_fetch needs params.server_id and params.tool');
        }

        // Ownership + enabled — cross-tenant access is structurally impossible.
        $server = $this->servers->findByIdAndUser($serverId, (int) $userId)
            ?? $this->toolRegistry->sharedServer($serverId, (int) $userId);
        if (null === $server || !$server->isEnabled()) {
            return NodeResult::failed('this data connection is not available');
        }

        // Topic entitlement re-check (plan 09 §3.2 run-time gate).
        if (!$this->topicAllowsServer($userId, $context->classification, $serverId)) {
            return NodeResult::failed('this topic is not allowed to use MCP data sources');
        }

        // The tool must actually exist on the server (hallucination guard) and
        // must not declare itself mutating (pull-only v1, plan 09 §2.4). A
        // server updated since its tool list was kept is asked once more.
        $catalogTool = $this->findTool($this->toolRegistry->toolsFor($server), $tool)
            ?? $this->findTool($this->freshTools($server), $tool);
        if (null === $catalogTool) {
            return NodeResult::failed(sprintf("the tool '%s' does not exist on this connection", $tool));
        }
        if ($this->isMutatingTool($catalogTool['annotations'])) {
            return NodeResult::failed(sprintf("the tool '%s' can modify data and is not allowed (read-only)", $tool));
        }

        $arguments = McpArgumentSchema::clean(
            $this->fetchArguments->complete($server, $catalogTool, $this->resolveArguments($node, $context), (string) $context->message->getText()),
            $catalogTool['inputSchema'],
        );

        if ($this->images->applies($server->getUrl(), $tool, $arguments)) {
            if ($userId <= 0) {
                return NodeResult::failed('this data connection is not available');
            }

            return $this->images->attach($server, $tool, $arguments, $this->language($context));
        }

        return $this->callTool($context, $node, $server, $serverId, $tool, $arguments, (int) $userId, McpArgumentCheck::problems($arguments, $catalogTool['inputSchema']));
    }

    /**
     * @param array<string, mixed>                    $arguments
     * @param list<array{kind: string, text: string}> $problems  what the tool's schema says is wrong with the arguments
     */
    private function callTool(
        NodeContext $context,
        TaskNode $node,
        McpServerConfig $server,
        int $serverId,
        string $tool,
        array $arguments,
        int $userId,
        array $problems,
    ): NodeResult {
        $gateName = sprintf('mcp:%d:%s', $serverId, $tool);
        $runId = is_numeric($context->options['saved_task_run_id'] ?? null) ? (int) $context->options['saved_task_run_id'] : 0;
        $unattended = $runId > 0 || true === ($context->options['saved_task'] ?? false);
        // A tool set to Approve waits for a person in chat too. The approval
        // is labelled with the chat message; once approved, the tool runs in
        // the approval handler and the answer lands in the thread.
        $requestedBy = $runId > 0
            ? sprintf('task_run:%d:%s', $runId, $node->id)
            : 'chat:'.(int) $context->message->getId();
        $outcome = $this->tools()->invoke(
            new ToolDescriptor($gateName, $tool, '', [], SideEffect::Read, ToolSource::Mcp, $userId, null, [
                'serverId' => $serverId,
                'tool' => $tool,
            ]),
            new ToolInvocation(
                $gateName,
                $arguments,
                new ToolCaller(
                    $userId,
                    ToolChannel::MCP_FETCH,
                    unattended: $unattended,
                    requestId: $requestedBy,
                    approvalId: $context->grantedApprovalId($node->id),
                ),
                decision: new GateRequest(
                    null,
                    $unattended ? PolicyContext::Unattended : PolicyContext::Interactive,
                    $requestedBy,
                    allowUnattended: true === ($context->options['allow_unattended'] ?? false),
                    alreadyApproved: $context->isApproved($node->id),
                ),
            ),
        );
        if (ToolOutcomeKind::NeedsApproval === $outcome->kind && null !== $outcome->approvalId) {
            return NodeResult::waitingApproval($outcome->approvalId, $arguments, [
                'tool' => $gateName,
                'side_effect' => SideEffect::Read->value,
            ]);
        }
        if (ToolOutcomeKind::Refused === $outcome->kind) {
            return NodeResult::failed($outcome->resultText);
        }
        if (true === ($outcome->details['transport'] ?? false)) {
            $status = $outcome->details['httpStatus'] ?? null;

            return $this->requestFailed($serverId, $server->getName(), $tool, $arguments, $outcome->resultText, is_int($status) ? $status : null);
        }

        /** @var list<array<string, mixed>> $content */
        $content = is_array($outcome->details['content'] ?? null) ? $outcome->details['content'] : [];
        $text = $this->formatContent($content, is_array($outcome->details['structured'] ?? null) ? $outcome->details['structured'] : null);
        if (true === ($outcome->details['toolError'] ?? false)) {
            $failure = $this->reportedError($serverId, $server->getName(), $tool, $arguments, $text);

            return new NodeResult($failure->status, $failure->text, $failure->files, $failure->metadata + [
                ToolCallRecovery::META => ['arguments' => $arguments, 'error' => mb_substr($text, 0, self::MAX_TOOL_ERROR_CHARS), 'problems' => $problems],
            ], $failure->error);
        }
        if ('' === trim($text)) {
            return $this->failReported(
                'McpFetchRunner: tool returned no content',
                $serverId,
                $tool,
                sprintf('%s returned no content.', $server->getName()),
                $this->callMetadata($serverId, $server->getName(), $tool, $arguments),
            );
        }

        $this->logger->info('McpFetchRunner: tool call succeeded', [
            'server_id' => $serverId,
            'tool' => $tool,
            'chars' => mb_strlen($text),
        ]);

        // A server drops fields its schema does not have without a word, and
        // answers a different question than the one asked.
        $ignored = array_values(array_filter($problems, static fn (array $problem): bool => McpArgumentCheck::UNKNOWN_FIELD === $problem['kind']));

        return NodeResult::ok($text, [], $this->callMetadata($serverId, $server->getName(), $tool, $arguments) + ([] === $ignored ? [] : [
            ToolCallRecovery::META => ['arguments' => $arguments, 'problems' => $ignored],
        ]));
    }

    /**
     * The tool answered with isError. Answer steps still run; the card stays failed.
     */
    /**
     * @param array<string, mixed> $arguments
     */
    private function reportedError(int $serverId, string $serverName, string $tool, array $arguments, string $detail): NodeResult
    {
        return $this->failReported(
            'McpFetchRunner: tool reported an error',
            $serverId,
            $tool,
            $this->reportedSentence($serverName, $detail),
            $this->callMetadata($serverId, $serverName, $tool, $arguments),
        );
    }

    /**
     * The call never produced a tool result (blocked URL, auth, HTTP error,
     * unreadable body). That is not the server reporting a tool error.
     *
     * @param array<string, mixed> $arguments
     */
    private function requestFailed(int $serverId, string $serverName, string $tool, array $arguments, string $detail, ?int $httpStatus = null): NodeResult
    {
        $detail = trim($detail);
        $error = '' === $detail
            ? sprintf('%s could not be reached.', $serverName)
            : sprintf('%s could not be reached: %s', $serverName, mb_substr($detail, 0, 300));

        return $this->failReported(
            'McpFetchRunner: tool request failed',
            $serverId,
            $tool,
            $error,
            $this->callMetadata($serverId, $serverName, $tool, $arguments),
            $httpStatus,
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function failReported(string $logMessage, int $serverId, string $tool, string $error, array $metadata, ?int $httpStatus = null): NodeResult
    {
        $context = [
            'server_id' => $serverId,
            'tool' => $tool,
            'error' => $error,
        ];
        if (null !== $httpStatus) {
            $context['status'] = $httpStatus;
        }
        $this->logger->warning($logMessage, $context);

        return NodeResult::reportableFailure($error, $metadata);
    }

    private function reportedSentence(string $serverName, string $detail): string
    {
        $detail = trim($detail);

        return '' === $detail
            ? sprintf('%s reported an error and gave no details.', $serverName)
            : sprintf('%s reported an error: %s', $serverName, mb_substr($detail, 0, 300));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{mcp: array{server_id: int, server: string, tool: string}, query: string, trace_input: array{server: string, tool: string, arguments: array<string, mixed>}}
     */
    private function callMetadata(int $serverId, string $serverName, string $tool, array $arguments = []): array
    {
        return [
            'mcp' => ['server_id' => $serverId, 'server' => $serverName, 'tool' => $tool],
            'query' => $serverName.' · '.$tool,
            'trace_input' => ['server' => $serverName, 'tool' => $tool, 'arguments' => $arguments],
        ];
    }

    /**
     * The per-user tool sub-catalog injected under the capability summary —
     * only when every plan-time gate passes; null keeps the whole block
     * invisible ({@see SkillDescriptor::$requiresDynamicNote}).
     *
     * @param array<string, mixed> $context
     */
    private function renderToolSubCatalog(?int $userId, array $context): ?string
    {
        if (null === $userId || $userId <= 0 || !$this->clientConfig->isClientEnabled($userId)) {
            return null;
        }

        $topicMetadata = is_array($context['topic_metadata'] ?? null) ? $context['topic_metadata'] : [];
        if (true !== ($topicMetadata['tool_mcp'] ?? null)) {
            return null;
        }
        $allowlist = $this->serverAllowlist($topicMetadata);
        $messageText = is_string($context['message_text'] ?? null) ? $context['message_text'] : '';

        $servers = [];
        $offered = [];
        $blocked = [];
        $named = [];
        foreach ([...$this->toolRegistry->catalogForUser($userId), ...$this->toolRegistry->sharedCatalogFor($userId)] as $entry) {
            $server = $entry['server'];
            $serverId = (int) $server->getId();
            if (null !== $allowlist && !in_array($serverId, $allowlist, true)) {
                continue;
            }
            $servers[$serverId] = $server;
            $offered[$serverId] = [];
            $blocked[$serverId] = [];
            foreach ($entry['tools'] as $tool) {
                if (PolicyOutcome::Block === $this->permissions->outcome($server, $tool['name'], SideEffect::Read)) {
                    // The name comes from the remote server: one line, so it cannot start a new prompt line.
                    $blocked[$serverId][] = McpToolPrompt::oneLine($tool['name'], 140);
                    continue;
                }
                if (!$this->isMutatingTool($tool['annotations'])) {
                    $offered[$serverId][] = $tool;
                }
            }
            if ('' !== $messageText && ConnectedSystemSortVote::containsWord($messageText, $server->getName())) {
                $named[] = $serverId;
            }
        }
        // A follow-up rarely names the connection again; the one the previous
        // turn read gets its schemas first all the same.
        $message = $context['message'] ?? null;
        $earlier = $message instanceof Message ? $this->earlierReads($message, $servers) : [];
        $toolLines = $this->toolPrompt->lines(
            $offered,
            array_values(array_unique([...$named, ...array_column($earlier, 'serverId')])),
            self::SCHEMA_BUDGET_CHARS,
            fn (int $serverId, string $tool): string => $this->fetchArguments->argumentHint($servers[$serverId]->getUrl(), $tool),
        );

        $lines = [];
        foreach ($servers as $serverId => $server) {
            if ([] === $toolLines[$serverId] && [] === $blocked[$serverId]) {
                continue;
            }
            $lines[] = sprintf('    • server_id %d "%s" — tools:', $serverId, $server->getName());
            if (in_array($serverId, $named, true)) {
                $lines[] = '      (the message names this connection: plan a fresh mcp_fetch of it for what it asks about, even when the thread seems to hold the answer; never only chat, never web_search)';
            }
            foreach ($toolLines[$serverId] as $toolLine) {
                $lines[] = '      - '.$toolLine;
            }
            foreach ([] === $toolLines[$serverId] ? [] : $this->fetchArguments->serverHints($offered[$serverId]) as $hint) {
                $lines[] = '      '.$hint;
            }
            if ([] !== $blocked[$serverId]) {
                $lines[] = sprintf(
                    '      (blocked by the owner, never plan these: %s. If the request needs one, answer that it is blocked in the connection\'s Permissions.)',
                    implode(', ', array_slice($blocked[$serverId], 0, self::MAX_BLOCKED_NAMES))
                        .(count($blocked[$serverId]) > self::MAX_BLOCKED_NAMES ? sprintf(' and %d more', count($blocked[$serverId]) - self::MAX_BLOCKED_NAMES) : ''),
                );
            }
        }

        if ([] === $lines) {
            return null;
        }
        if ([] !== $earlier) {
            $before = ['    This message follows a turn that read a connection. These calls answered it:'];
            foreach ($earlier as $read) {
                $before[] = sprintf('      - server_id %d tool %s with %s', $read['serverId'], $read['tool'], $read['input']);
            }
            $before[] = '    When the message asks about the same data (another order, filter, field or measure), plan mcp_fetch with one of these calls: keep its arguments and change only what the message asks for.';
            $lines = [...$before, ...$lines];
        }

        return "  Available connections for this user:\n".implode("\n", $lines);
    }

    /**
     * The reads of the chat's previous turn that worked, for a follow-up: a
     * planner that sees the call that answered "which artist plays longest"
     * changes its sort for "and the shortest?" instead of starting over.
     * Reads of a connection the planner is not offered are left out.
     *
     * @param array<int, McpServerConfig> $servers the connections the planner is offered
     *
     * @return list<array{serverId: int, tool: string, input: string}>
     */
    private function earlierReads(Message $message, array $servers): array
    {
        $chatId = $message->getChatId();
        $messageId = $message->getId();
        if (null === $this->plans || null === $chatId || null === $messageId) {
            return [];
        }
        $reads = [];
        foreach ($this->plans->previousConnectionReads($chatId, $messageId) as $read) {
            if (!isset($servers[$read['serverId']])) {
                continue;
            }
            $reads[] = [
                'serverId' => $read['serverId'],
                'tool' => McpToolPrompt::oneLine($read['tool'], 140),
                'input' => McpToolPrompt::oneLine($read['input'], self::MAX_EARLIER_INPUT_CHARS),
            ];
        }

        return $reads;
    }

    /**
     * Notion reads the model rarely plans by itself: an image from a page,
     * meeting notes, and a question about a database. A chat-only plan,
     * including the fallback after an earlier Notion turn, never reaches the
     * connection.
     *
     * @param array<string, mixed> $payload
     * @param list<string>|null    $allowed
     *
     * @return array<string, mixed>
     */
    private function adjustNotionPlans(array $payload, string $messageText, ?int $userId, ?array $allowed, string $topic): array
    {
        if (!(new \ReflectionProperty(self::class, 'clientConfig'))->isInitialized($this)) {
            return $payload;
        }
        if (null !== $allowed && !in_array(Capability::McpFetch->value, $allowed, true)) {
            return $payload;
        }
        if (null === $userId || $userId <= 0
            || !$this->clientConfig->isClientEnabled($userId)
            || !$this->routingConfig->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, $userId, false)) {
            return $payload;
        }
        // The stream writes CHAT before classification. That is not a prompt
        // topic, so it must not hide a connection the person named.
        if (self::isPlaceholderTopic($topic)) {
            $topic = 'general';
        }

        $server = null;
        $candidates = $this->servers->findEnabledByUser($userId);
        foreach ($this->toolRegistry->sharedCatalogFor($userId) as $entry) {
            $candidates[] = $entry['server'];
        }
        foreach ($candidates as $candidate) {
            if (NotionToolHints::HOST !== strtolower((string) parse_url($candidate->getUrl(), PHP_URL_HOST))) {
                continue;
            }
            if (!$this->topicAllowsServer($userId, ['topic' => $topic], (int) $candidate->getId())) {
                continue;
            }
            $server = $candidate;
            break;
        }
        if (null === $server || !NotionImagePlan::mentions($messageText, $server->getName())) {
            return $payload;
        }

        $tools = [];
        foreach ($this->toolRegistry->toolsFor($server) as $tool) {
            $tools[NotionToolHints::bare($tool['name'])] ??= $tool['name'];
        }
        $serverId = (int) $server->getId();

        if (null === $allowed || in_array(Capability::ComposeReply->value, $allowed, true)) {
            $adjusted = NotionImagePlan::install($payload, $messageText, $serverId, $tools['search'] ?? '', $tools[NotionImagePlan::URLS_TOOL] ?? '', $server->getName(), $allowed);
            if ($adjusted !== $payload) {
                return $adjusted;
            }
        }
        $adjusted = NotionReadPlan::installMeetings($payload, $messageText, $serverId, $tools[NotionReadPlan::MEETINGS_TOOL] ?? '', $allowed);
        if ($adjusted !== $payload) {
            return $adjusted;
        }

        return NotionReadPlan::installDatabase($payload, $messageText, $serverId, $tools['search'] ?? '', $tools['fetch'] ?? '', $tools[NotionReadPlan::ROWS_TOOL] ?? '', $allowed);
    }

    /**
     * Topics written before classification. `unknown` in any case; the others
     * only as written, so a user's prompt named `chat` keeps its topic.
     */
    private static function isPlaceholderTopic(string $topic): bool
    {
        return '' === $topic || 'unknown' === strtolower($topic) || in_array($topic, ['CHAT', 'CONTINUE'], true);
    }

    /**
     * @param array<string, mixed> $classification
     */
    private function topicAllowsServer(?int $userId, array $classification, int $serverId): bool
    {
        $topic = is_string($classification['topic'] ?? null) ? $classification['topic'] : '';
        if ('' === $topic) {
            return false;
        }

        try {
            $promptData = $this->promptService->getPromptWithMetadata($topic, (int) $userId);
        } catch (\Throwable) {
            return false;
        }
        $metadata = is_array($promptData['metadata'] ?? null) ? $promptData['metadata'] : [];

        if (true !== ($metadata['tool_mcp'] ?? null)) {
            return false;
        }

        $allowlist = $this->serverAllowlist($metadata);

        return null === $allowlist || in_array($serverId, $allowlist, true);
    }

    /**
     * Parse the optional `mcp_servers` prompt metadata (comma-separated
     * McpServerConfig ids). Null = no restriction (all connected servers).
     *
     * @param array<string, mixed> $topicMetadata
     *
     * @return list<int>|null
     */
    private function serverAllowlist(array $topicMetadata): ?array
    {
        $raw = $topicMetadata['mcp_servers'] ?? null;
        if (!is_string($raw) || '' === trim($raw)) {
            return null;
        }

        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if (is_numeric($part) && (int) $part > 0) {
                $ids[] = (int) $part;
            }
        }

        return [] === $ids ? null : $ids;
    }

    /**
     * @param list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}> $tools
     *
     * @return array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}|null
     */
    private function findTool(array $tools, string $tool): ?array
    {
        foreach ($tools as $candidate) {
            if ($candidate['name'] === $tool) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The server's tools as it lists them now; empty when it cannot be asked.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}>
     */
    private function freshTools(McpServerConfig $server): array
    {
        try {
            return $this->toolRegistry->refresh($server);
        } catch (\Throwable $e) {
            $this->logger->info('McpFetchRunner: tool list not refreshed', ['server_id' => $server->getId(), 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Pull-only v1: refuse tools that DECLARE themselves mutating via the
     * spec's tool annotations, an additive write (`destructiveHint: false`
     * without `readOnlyHint: true`) too. Tools without annotations are
     * allowed — most read tools don't carry them, and the planner catalog
     * only offered read-safe entries in the first place.
     *
     * @param array<string, mixed> $annotations
     */
    private function isMutatingTool(array $annotations): bool
    {
        return McpToolAnnotations::changesSomething($annotations);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveArguments(TaskNode $node, NodeContext $context): array
    {
        $inputs = $context->resolveInputs($node);
        $arguments = $inputs['arguments'] ?? null;

        if (is_array($arguments)) {
            return $arguments;
        }
        if (is_string($arguments) && '' !== trim($arguments)) {
            $decoded = json_decode($arguments, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private function tools(): ToolInvoker
    {
        return $this->toolInvoker->get() ?? new ToolInvoker([
            new McpToolExecutor($this->client, $this->servers, $this->toolRegistry),
        ]);
    }

    /**
     * Flatten the tool result's content blocks into one citable text block
     * for downstream `$nX.text` consumers (plan 09 §2.7 uniform shape). The
     * structured result follows as JSON unless a text block already is it:
     * a server may give only a summary as text ("the paths of the files")
     * and the data in it (each file's artist, album and duration).
     *
     * @param list<array<string, mixed>> $content
     * @param array<mixed>|null          $structured
     */
    private function formatContent(array $content, ?array $structured = null): string
    {
        $parts = [];
        $repeated = false;
        foreach ($content as $block) {
            $type = $block['type'] ?? null;
            if ('text' === $type && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
                $repeated = $repeated || (null !== $structured && json_decode($block['text'], true) == $structured);
            } elseif (is_array($block['resource'] ?? null) && is_string($block['resource']['text'] ?? null)) {
                $parts[] = $block['resource']['text'];
            }
        }
        if (null !== $structured && [] !== $structured && !$repeated) {
            $json = json_encode($structured, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_string($json)) {
                $parts[] = StructuredField::STRUCTURED_MARKER.$json;
            }
        }

        $text = trim(implode("\n\n", $parts));
        if (mb_strlen($text) > self::MAX_OUTPUT_CHARS) {
            $text = mb_substr($text, 0, self::MAX_OUTPUT_CHARS).'…';
        }

        return $text;
    }

    private function language(NodeContext $context): string
    {
        $classified = $context->classification['language'] ?? null;
        if (is_string($classified) && '' !== $classified) {
            return $classified;
        }
        $stored = $context->message->getLanguage();

        return '' !== $stored ? $stored : 'en';
    }
}
