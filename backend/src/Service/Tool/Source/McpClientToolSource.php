<?php

declare(strict_types=1);

namespace App\Service\Tool\Source;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\Entity\McpServerConfig;
use App\Model\Mcp\McpToolUi;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpToolAnnotations;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Permissions\McpToolPermissions;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Tool\Policy\McpToolMeta;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;
use App\Service\Tool\ToolSourceInterface;

/**
 * The person's MCP connections as tools of the registry: the chat loop, the
 * Hub and the Notion steps find them here. While the MCP client is off for
 * the person ({@see McpClientConfig::isClientEnabled()}) there are none, so
 * no path offers or calls a connection (admin field `MCP_CLIENT_ENABLED`).
 * A tool that changes nothing is one while the person may read from
 * connected tools (`MULTITASK.MCP_FETCH_ENABLED`); any other while they may
 * act through them (`MULTITASK.MCP_ACTION_ENABLED`). Which is which, and
 * how the switches resolve (the person, their group, the instance), is the
 * same as for the planner's mcp_fetch and mcp_action steps
 * ({@see McpToolAnnotations::changesSomething()}).
 */
final readonly class McpClientToolSource implements ToolSourceInterface
{
    /**
     * Context key: a list of connection ids. Only those of the person's own
     * connections are asked for their tools, and none someone else shares.
     */
    public const CONTEXT_SERVER_IDS = 'mcpServerIds';

    public function __construct(
        private McpToolRegistry $mcpToolRegistry,
        private McpToolCatalogAdapter $catalogAdapter,
        private McpToolPermissions $permissions,
        private McpClientConfig $clientConfig,
        private MultitaskRoutingConfig $routing,
    ) {
    }

    public function source(): ToolSource
    {
        return ToolSource::Mcp;
    }

    public function describe(int $userId, array $context = []): array
    {
        if ($userId < 1 || !$this->clientConfig->isClientEnabled($userId)) {
            return [];
        }
        $reads = $this->routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, $userId, false);
        $acts = $this->routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, $userId, false);
        if (!$reads && !$acts) {
            return [];
        }

        $only = $context[self::CONTEXT_SERVER_IDS] ?? null;
        $only = is_array($only) ? array_values(array_filter($only, 'is_int')) : null;

        $descriptors = [];
        foreach ($this->mcpToolRegistry->catalogForUser($userId, $only) as $entry) {
            $server = $entry['server'];
            $serverId = (int) $server->getId();
            if ($serverId < 1) {
                continue;
            }
            $callNames = $this->catalogAdapter->callNames($serverId, array_column($entry['tools'], 'name'));
            foreach ($entry['tools'] as $tool) {
                $annotations = $tool['annotations'];
                $readOnly = isset($annotations['readOnlyHint']) ? (bool) $annotations['readOnlyHint'] : null;
                $destructive = isset($annotations['destructiveHint']) ? (bool) $annotations['destructiveHint'] : null;
                $schema = $tool['inputSchema'];
                $class = SideEffect::fromHints($readOnly, $destructive);
                if (!(McpToolAnnotations::changesSomething($annotations) ? $acts : $reads)) {
                    continue;
                }
                $descriptors[] = new ToolDescriptor(
                    name: sprintf('mcp:%d:%s', $serverId, (string) $tool['name']),
                    title: (string) $tool['name'],
                    description: $tool['description'],
                    inputSchema: $schema,
                    sideEffect: $class,
                    source: ToolSource::Mcp,
                    ownerId: $userId,
                    meta: [
                        'serverId' => $serverId,
                        'serverName' => $server->getName(),
                        'tool' => (string) $tool['name'],
                        McpToolMeta::CONNECTION_OUTCOME => $this->permissions->outcome($server, (string) $tool['name'], $class)->value,
                        McpToolMeta::SERVER_URL => $server->getUrl(),
                        'gatewayName' => $callNames[$tool['name']],
                        'annotations' => $annotations,
                    ],
                    ui: McpToolUi::fromArray($tool['ui'] ?? null),
                );
            }
        }
        if (null !== $only || !$reads) {
            return $descriptors;
        }
        foreach ($this->mcpToolRegistry->sharedCatalogFor($userId) as $entry) {
            array_push($descriptors, ...$this->sharedReads($userId, $entry['server'], $entry['tools']));
        }

        return $descriptors;
    }

    /**
     * A shared connection is read-only. Only tools the server declares
     * read-only are published, so the gate cannot treat anything else as an
     * allowed call.
     *
     * @param list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>, ui?: array{resourceUri: string|null, visibility: list<string>}}> $tools
     *
     * @return list<ToolDescriptor>
     */
    private function sharedReads(int $userId, McpServerConfig $server, array $tools): array
    {
        $serverId = (int) $server->getId();
        if ($serverId < 1) {
            return [];
        }
        $callNames = $this->catalogAdapter->callNames($serverId, array_column($tools, 'name'));
        $descriptors = [];
        foreach ($tools as $tool) {
            $annotations = $tool['annotations'];
            if (SideEffect::Read !== McpToolPermissions::classOf($annotations) || true === ($annotations['destructiveHint'] ?? null)) {
                continue;
            }
            $name = (string) $tool['name'];
            $outcome = $this->permissions->outcome($server, $name, SideEffect::Read);
            if (PolicyOutcome::Block === $outcome) {
                continue;
            }
            $descriptors[] = new ToolDescriptor(
                name: sprintf('mcp:%d:%s', $serverId, $name),
                title: $name,
                description: $tool['description'],
                inputSchema: $tool['inputSchema'],
                sideEffect: SideEffect::Read,
                source: ToolSource::Mcp,
                ownerId: $userId,
                meta: [
                    'serverId' => $serverId,
                    'serverName' => $server->getName(),
                    'tool' => $name,
                    McpToolMeta::CONNECTION_OUTCOME => $outcome->value,
                    McpToolMeta::SERVER_URL => $server->getUrl(),
                    'shared' => true,
                    'gatewayName' => $callNames[$name],
                    'annotations' => $annotations,
                ],
                ui: McpToolUi::fromArray($tool['ui'] ?? null),
            );
        }

        return $descriptors;
    }
}
