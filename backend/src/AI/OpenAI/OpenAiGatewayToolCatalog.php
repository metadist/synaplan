<?php

declare(strict_types=1);

namespace App\AI\OpenAI;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\AI\Messages\Tools\CodeExecutionTool;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\KnowledgeSearchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\AI\Tool\OpenAiToolShapes;
use App\Entity\User;
use App\Service\Compute\ComputeRunGrant;
use App\Service\Mcp\McpClientConfig;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\Office\Assistant\EditorKnowledge;
use App\Service\Runtime\RuntimeProfile;

/**
 * OpenAI Chat Completions policy for Synaplan-owned tools.
 *
 * A call does what an OpenAI call does unless the client asks for more: a
 * Synaplan tool is declared only when the request names it in
 * `synaplan_tools` ({@see self::SERVER_TOOLS}). Then:
 * - `mcp`: the user's read-only MCP tools, when
 *   {@see McpClientConfig::isClientEnabled()} and a server is connected.
 * - `web_search`: when Brave is available and WEB_SEARCH_MODE is not `off`.
 * - `code_execution`: when the caller holds the compute grant.
 *
 * Name collision: a Synaplan declaration whose function name is already in
 * the client's tools[] is skipped (the client owns that name).
 *
 * @phpstan-type DispatchEntry array{kind: string, serverId: int, tool: string, annotations: array<string, mixed>}
 * @phpstan-type CatalogSnapshot array{
 *     tools: list<array<string, mixed>>,
 *     dispatch: array<string, DispatchEntry>
 * }
 */
final readonly class OpenAiGatewayToolCatalog
{
    public const WEB_SEARCH = 'web_search';
    public const MCP = 'mcp';
    public const CODE_EXECUTION = 'code_execution';

    /** Added by the gateway to the requests of the office editor, never asked for by a client ({@see EditorKnowledge}). */
    public const EDITOR_KNOWLEDGE = 'editor_knowledge';

    /** The names a client may list in `synaplan_tools`. */
    public const SERVER_TOOLS = [self::WEB_SEARCH, self::MCP, self::CODE_EXECUTION];

    public function __construct(
        private McpToolCatalogAdapter $mcpCatalogAdapter,
        private McpClientConfig $mcpClientConfig,
        private WebSearchTool $webSearchTool,
        private MessagesGatewayConfig $messagesGatewayConfig,
        private ?CodeExecutionTool $codeExecutionTool = null,
        private ?ComputeRunGrant $computeRunGrant = null,
        private ?EditorKnowledge $editorKnowledge = null,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $clientTools OpenAI function declarations
     * @param list<string>               $requested   names from {@see self::SERVER_TOOLS} the client opted into, and {@see self::EDITOR_KNOWLEDGE}
     *
     * @return CatalogSnapshot
     */
    public function build(User $user, array $clientTools, array $requested, ?RuntimeProfile $assistant = null): array
    {
        $taken = $this->clientFunctionNames($clientTools);
        $tools = [];
        $dispatch = [];
        $wants = array_fill_keys($requested, true);

        $mcp = isset($wants[self::MCP]) ? $this->mcpDeclarations((int) $user->getId()) : [];
        foreach ($mcp as $row) {
            $name = $row['tool']['name'];
            if (isset($taken[$name]) || isset($dispatch[$name])) {
                continue;
            }
            $tools[] = $row['openai'];
            $dispatch[$name] = $row['dispatch'];
            $taken[$name] = true;
        }

        $web = isset($wants[self::WEB_SEARCH]) ? $this->webSearchDeclaration($user, $taken) : null;
        if (null !== $web) {
            $tools[] = $web['openai'];
            $dispatch[WebSearchTool::NAME] = $web['dispatch'];
        }

        $code = isset($wants[self::CODE_EXECUTION]) ? $this->codeExecutionDeclaration($user, $taken, $assistant) : null;
        if (null !== $code) {
            $tools[] = $code['openai'];
            $dispatch[CodeExecutionTool::NAME] = $code['dispatch'];
        }

        $knowledge = isset($wants[self::EDITOR_KNOWLEDGE]) ? $this->editorKnowledgeDeclaration($user, $taken) : null;
        if (null !== $knowledge) {
            $tools[] = $knowledge['openai'];
            $dispatch[KnowledgeSearchTool::NAME] = $knowledge['dispatch'];
        }

        return ['tools' => $tools, 'dispatch' => $dispatch];
    }

    /**
     * @return list<array{tool: array<string, mixed>, openai: array<string, mixed>, dispatch: DispatchEntry}>
     */
    private function mcpDeclarations(int $userId): array
    {
        if ($userId <= 0 || !$this->mcpClientConfig->isClientEnabled($userId)) {
            return [];
        }

        $mcp = $this->mcpCatalogAdapter->toAnthropicTools($userId, includeMutating: false);
        if ([] === $mcp['tools']) {
            return [];
        }

        $out = [];
        $openaiTools = OpenAiToolShapes::toChatCompletionsTools($mcp['tools']);
        foreach ($mcp['tools'] as $i => $tool) {
            $name = $tool['name'];
            if ('' === $name || !isset($mcp['dispatch'][$name])) {
                continue;
            }
            $out[] = [
                'tool' => $tool,
                'openai' => $openaiTools[$i] ?? OpenAiToolShapes::toChatCompletionsTools([$tool])[0],
                'dispatch' => [
                    'kind' => GatewayToolCatalog::KIND_MCP,
                    'serverId' => $mcp['dispatch'][$name]['serverId'],
                    'tool' => $mcp['dispatch'][$name]['tool'],
                    'annotations' => $mcp['dispatch'][$name]['annotations'],
                ],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, true> $taken
     *
     * @return array{openai: array<string, mixed>, dispatch: DispatchEntry}|null
     */
    private function webSearchDeclaration(User $user, array $taken): ?array
    {
        if (isset($taken[WebSearchTool::NAME])) {
            return null;
        }
        if (MessagesGatewayConfig::WEB_SEARCH_OFF === $this->messagesGatewayConfig->webSearchMode($user->getId())) {
            return null;
        }
        if (!$this->webSearchTool->isAvailable()) {
            return null;
        }

        $openai = OpenAiToolShapes::toChatCompletionsTools([$this->webSearchTool->declaration()])[0];

        return [
            'openai' => $openai,
            'dispatch' => [
                'kind' => GatewayToolCatalog::KIND_NATIVE,
                'serverId' => 0,
                'tool' => WebSearchTool::NAME,
                'annotations' => ['readOnlyHint' => true],
            ],
        ];
    }

    /**
     * @param array<string, true> $taken
     *
     * @return array{openai: array<string, mixed>, dispatch: DispatchEntry}|null
     */
    private function codeExecutionDeclaration(User $user, array $taken, ?RuntimeProfile $assistant): ?array
    {
        if (isset($taken[CodeExecutionTool::NAME]) || null === $this->codeExecutionTool || null === $this->computeRunGrant) {
            return null;
        }
        if (!$this->computeRunGrant->allows($user->getId(), $assistant)) {
            return null;
        }

        $openai = OpenAiToolShapes::toChatCompletionsTools([$this->codeExecutionTool->declaration()])[0];

        return [
            'openai' => $openai,
            'dispatch' => [
                'kind' => GatewayToolCatalog::KIND_NATIVE,
                'serverId' => 0,
                'tool' => CodeExecutionTool::NAME,
                'annotations' => ['readOnlyHint' => false],
            ],
        ];
    }

    /**
     * @param array<string, true> $taken
     *
     * @return array{openai: array<string, mixed>, dispatch: DispatchEntry}|null
     */
    private function editorKnowledgeDeclaration(User $user, array $taken): ?array
    {
        if (isset($taken[KnowledgeSearchTool::NAME]) || null === $this->editorKnowledge || !$this->editorKnowledge->isOffered($user)) {
            return null;
        }

        return [
            'openai' => OpenAiToolShapes::toChatCompletionsTools([$this->editorKnowledge->declaration($user)])[0],
            'dispatch' => [
                'kind' => GatewayToolCatalog::KIND_NATIVE,
                'serverId' => 0,
                'tool' => KnowledgeSearchTool::NAME,
                'annotations' => ['readOnlyHint' => true],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $clientTools
     *
     * @return array<string, true>
     */
    private function clientFunctionNames(array $clientTools): array
    {
        $names = [];
        foreach ($clientTools as $tool) {
            $name = null;
            if (isset($tool['function']['name']) && is_string($tool['function']['name'])) {
                $name = $tool['function']['name'];
            } elseif (isset($tool['name']) && is_string($tool['name'])) {
                $name = $tool['name'];
            }
            if (is_string($name) && '' !== $name) {
                $names[$name] = true;
            }
        }

        return $names;
    }
}
