<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Entity\User;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;
use App\Service\Tool\Source\McpClientToolSource;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use Mcp\Schema\Tool;

/**
 * The tools a hub client may call: those of the services the person shared,
 * as far as the sharing level and the client's grant reach.
 *
 * Built from the tool registry, so a tool is in the hub only while it is in
 * the registry for the person. Left out: shared organisation tools and the
 * shared Notion (the person did not connect them), tools the person blocked,
 * and tools that would ask for an approval while approvals are off (the hub
 * never runs such a call without one).
 */
final readonly class HubCatalog
{
    private const MAX_NAME_CHARS = 128;

    public function __construct(
        private ToolRegistry $registry,
        private HubSharing $sharing,
        private ToolsConfig $toolsConfig,
        private ApprovalPolicy $policy,
    ) {
    }

    /**
     * @return list<HubTool>
     */
    public function toolsFor(User $user, HubAccess $access): array
    {
        $userId = (int) $user->getId();
        if (!$access->any() || !$this->toolsConfig->isHubEnabled($userId)) {
            return [];
        }
        $levels = $this->sharing->levels($userId);
        if ([] === $levels) {
            return [];
        }

        $approvals = $this->toolsConfig->isApprovalsEnabled($userId);
        // Only the shared connections are asked for their tools, not every one the person has.
        $context = [McpClientToolSource::CONTEXT_SERVER_IDS => self::sharedIds($levels, HubSharing::KIND_MCP)];
        $tools = [];
        foreach ($this->registry->forUser($userId, $context) as $descriptor) {
            $service = self::serviceOf($descriptor, $userId);
            if (null === $service) {
                continue;
            }
            $level = $levels[$service->key()] ?? HubLevel::Off;
            if (!$level->reaches($descriptor->sideEffect) || !$access->reaches($descriptor->sideEffect)) {
                continue;
            }
            $outcome = $this->policy->decide($descriptor, $userId, PolicyContext::Interactive);
            if (PolicyOutcome::Block === $outcome || (PolicyOutcome::Approve === $outcome && !$approvals)) {
                continue;
            }
            $tool = self::hubTool($descriptor, $service, $outcome);
            $tools[$tool->name] ??= $tool;
        }

        return array_values($tools);
    }

    public function find(User $user, HubAccess $access, string $name): ?HubTool
    {
        foreach ($this->toolsFor($user, $access) as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @param array<string, HubLevel> $levels
     *
     * @return list<int>
     */
    private static function sharedIds(array $levels, string $kind): array
    {
        $ids = [];
        foreach (array_keys($levels) as $key) {
            [$keyKind, $id] = explode(':', $key, 2);
            if ($keyKind === $kind) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /** The person's own service a registry entry belongs to, or null. */
    private static function serviceOf(ToolDescriptor $descriptor, int $userId): ?HubServiceRef
    {
        if (true === ($descriptor->meta['shared'] ?? false)) {
            return null;
        }
        if (ToolSource::Mcp === $descriptor->source) {
            $serverId = $descriptor->meta['serverId'] ?? null;
            $name = $descriptor->meta['serverName'] ?? null;

            return is_int($serverId) && $serverId > 0 && is_string($name) ? new HubServiceRef(HubSharing::KIND_MCP, $serverId, $name) : null;
        }
        if (ToolSource::Custom === $descriptor->source && $descriptor->ownerId === $userId) {
            $toolId = $descriptor->meta['toolId'] ?? null;

            return is_int($toolId) && $toolId > 0 ? new HubServiceRef(HubSharing::KIND_CUSTOM, $toolId, $descriptor->title) : null;
        }

        return null;
    }

    private static function hubTool(ToolDescriptor $descriptor, HubServiceRef $service, PolicyOutcome $outcome): HubTool
    {
        $mcp = HubSharing::KIND_MCP === $service->kind;
        $tool = $mcp && is_string($descriptor->meta['tool'] ?? null) ? $descriptor->meta['tool'] : $descriptor->title;
        $annotations = $mcp && is_array($descriptor->meta['annotations'] ?? null) ? $descriptor->meta['annotations'] : self::hintsOf($descriptor->sideEffect);

        return new HubTool(
            name: $mcp ? $descriptor->callName() : self::customName($service->id, $descriptor->name),
            title: $mcp ? $service->name.' · '.$tool : $service->name,
            description: $descriptor->description,
            inputSchema: self::inputSchema($descriptor->inputSchema),
            sideEffect: $descriptor->sideEffect,
            permission: PolicyOutcome::Approve === $outcome ? 'approve' : 'auto',
            service: $service,
            annotations: $annotations,
            descriptor: $descriptor,
        );
    }

    /**
     * The schema as JSON Schema wants it: a decoded `{}` is an empty PHP
     * array and would go out as `[]`. The MCP SDK's normaliser puts the
     * objects back; a schema it refuses goes out as it came.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function inputSchema(array $schema): array
    {
        if ([] === $schema) {
            return ['type' => 'object', 'properties' => new \stdClass()];
        }
        try {
            return (new Tool('hub', null, $schema + ['type' => 'object'], null, null))->inputSchema;
        } catch (\Throwable) {
            return $schema;
        }
    }

    /**
     * `custom__<id>__<name>`: the registry name (`custom:<name>`) has a colon,
     * which an MCP tool name may not carry.
     */
    private static function customName(int $toolId, string $registryName): string
    {
        $name = sprintf('custom__%d__%s', $toolId, preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) preg_replace('/^custom:/', '', $registryName)));

        return substr($name, 0, self::MAX_NAME_CHARS);
    }

    /**
     * MCP hints for a custom tool, from the class its author declared.
     *
     * @return array<string, bool>
     */
    private static function hintsOf(SideEffect $class): array
    {
        return match ($class) {
            SideEffect::Read => ['readOnlyHint' => true, 'openWorldHint' => true],
            SideEffect::Write => ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true],
            SideEffect::Destructive => ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true],
        };
    }
}
