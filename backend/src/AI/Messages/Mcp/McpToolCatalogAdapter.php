<?php

declare(strict_types=1);

namespace App\AI\Messages\Mcp;

use App\Service\Mcp\McpToolAnnotations;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Permissions\McpToolPermissions;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Tool\Policy\PolicyOutcome;

/**
 * Maps {@see McpToolRegistry::catalogForUser()} to Anthropic `tools[]`.
 *
 * Names are namespaced `mcp__{serverId}__{tool}` (Claude Code convention) so
 * tools stay unique across servers. Anthropic constrains names to
 * `^[a-zA-Z0-9_-]{1,128}$` — sanitise and clamp.
 *
 * @phpstan-type AnthropicTool array{
 *     name: string,
 *     description: string,
 *     input_schema: array<string, mixed>
 * }
 * @phpstan-type DispatchEntry array{
 *     serverId: int,
 *     tool: string,
 *     annotations: array<string, mixed>
 * }
 * @phpstan-type CatalogSnapshot array{
 *     tools: list<AnthropicTool>,
 *     dispatch: array<string, DispatchEntry>
 * }
 */
final readonly class McpToolCatalogAdapter
{
    public const NAME_PREFIX = 'mcp__';
    private const MAX_NAME_LEN = 128;
    /** The chat and some providers cut a name here, and the mark is at its end. */
    private const MAX_MARKED_LEN = 64;
    private const MARK_LEN = 8;

    public function __construct(
        private McpToolRegistry $toolRegistry,
        private McpToolPermissions $permissions = new McpToolPermissions(),
        private ?MultitaskRoutingConfig $routing = null,
    ) {
    }

    /**
     * The kinds of connection tool the person may use now: tools that change
     * nothing while `MULTITASK.MCP_FETCH_ENABLED` is on, any other while
     * `MCP_ACTION_ENABLED` is on.
     *
     * @return array{reads: bool, acts: bool}
     */
    public function allowedKinds(int $userId): array
    {
        return [
            'reads' => $this->routing?->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, $userId, false) ?? true,
            'acts' => $this->routing?->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, $userId, false) ?? true,
        ];
    }

    /**
     * Build a deterministic Anthropic tools list + reverse dispatch map.
     * Sorted by namespaced name so the cache prefix is session-stable.
     * A tool that changes nothing is listed only while the person may read
     * from connected tools, any other only while they may act through them
     * (`MULTITASK.MCP_FETCH_ENABLED`, `MCP_ACTION_ENABLED`), as the tool
     * registry offers them ({@see \App\Service\Tool\Source\McpClientToolSource}).
     *
     * @return CatalogSnapshot
     */
    public function toAnthropicTools(int $userId, bool $includeMutating = false): array
    {
        /** @var array<string, array{tool: AnthropicTool, dispatch: DispatchEntry}> $byName */
        $byName = [];
        ['reads' => $reads, 'acts' => $acts] = $this->allowedKinds($userId);
        if (!$reads && !$acts) {
            return ['tools' => [], 'dispatch' => []];
        }

        foreach ($this->toolRegistry->catalogForUser($userId) as $entry) {
            $server = $entry['server'];
            $serverId = (int) $server->getId();
            if ($serverId <= 0 || !$server->isEnabled()) {
                continue;
            }

            $callNames = $this->callNames($serverId, array_column($entry['tools'], 'name'));
            foreach ($entry['tools'] as $tool) {
                if (!$includeMutating && $this->isMutatingTool($tool['annotations'])) {
                    continue;
                }
                if (!(McpToolAnnotations::changesSomething($tool['annotations']) ? $acts : $reads)) {
                    continue;
                }
                if (PolicyOutcome::Block === $this->permissions->outcomeForTool($server, $tool)) {
                    continue;
                }

                $namespaced = $callNames[$tool['name']];
                $schema = $tool['inputSchema'];
                if ([] === $schema) {
                    $schema = ['type' => 'object', 'properties' => []];
                } elseif (!isset($schema['type'])) {
                    $schema['type'] = 'object';
                }

                $byName[$namespaced] = [
                    'tool' => [
                        'name' => $namespaced,
                        'description' => $tool['description'],
                        'input_schema' => $schema,
                    ],
                    'dispatch' => [
                        'serverId' => $serverId,
                        'tool' => $tool['name'],
                        'annotations' => $tool['annotations'],
                    ],
                ];
            }
        }

        ksort($byName, \SORT_STRING);

        $tools = [];
        $dispatch = [];
        foreach ($byName as $name => $row) {
            $tools[] = $row['tool'];
            $dispatch[$name] = $row['dispatch'];
        }

        return ['tools' => $tools, 'dispatch' => $dispatch];
    }

    /**
     * The name a model calls each tool of one connection by. Two tools can end
     * up with the same one (`a.b` and `a_b`, or two very long names): then the
     * tool really called that keeps it, and the others get a mark of their own
     * name. Pass every tool of the connection, or the names depend on which
     * ones are allowed.
     *
     * @param list<string> $toolNames
     *
     * @return array<string, string> by the name the server gave
     */
    public function callNames(int $serverId, array $toolNames): array
    {
        $names = [];
        foreach ($toolNames as $toolName) {
            $names[$toolName] = $this->namespace($serverId, $toolName);
        }
        $uses = array_count_values($names);
        foreach ($names as $toolName => $name) {
            $toolName = (string) $toolName;
            if ($uses[$name] > 1 && $name !== self::NAME_PREFIX.$serverId.'__'.$toolName) {
                $mark = '_'.substr(hash('sha256', $toolName), 0, self::MARK_LEN);
                $names[$toolName] = substr($name, 0, self::MAX_MARKED_LEN - strlen($mark)).$mark;
            }
        }

        return $names;
    }

    private function namespace(int $serverId, string $toolName): string
    {
        $sanitizedTool = preg_replace('/[^a-zA-Z0-9_-]/', '_', $toolName) ?? 'tool';
        $name = self::NAME_PREFIX.$serverId.'__'.$sanitizedTool;
        if (strlen($name) > self::MAX_NAME_LEN) {
            $name = substr($name, 0, self::MAX_NAME_LEN);
        }

        return $name;
    }

    /**
     * @return array{serverId: int, tool: string}|null
     */
    public function parseNamespaced(string $name): ?array
    {
        if (!str_starts_with($name, self::NAME_PREFIX)) {
            return null;
        }

        $rest = substr($name, strlen(self::NAME_PREFIX));
        $parts = explode('__', $rest, 2);
        if (2 !== count($parts) || !is_numeric($parts[0]) || '' === $parts[1]) {
            return null;
        }

        return [
            'serverId' => (int) $parts[0],
            'tool' => $parts[1],
        ];
    }

    public function isOurs(string $toolName): bool
    {
        return str_starts_with($toolName, self::NAME_PREFIX);
    }

    /**
     * @param array<string, mixed> $annotations
     */
    public function isMutatingTool(array $annotations): bool
    {
        if (false === ($annotations['readOnlyHint'] ?? null)) {
            return true;
        }

        return true === ($annotations['destructiveHint'] ?? null);
    }
}
