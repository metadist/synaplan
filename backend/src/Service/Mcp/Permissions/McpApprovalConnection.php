<?php

declare(strict_types=1);

namespace App\Service\Mcp\Permissions;

use App\Repository\McpServerConfigRepository;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;

/**
 * Names the connection behind an MCP approval and says where its
 * permissions are changed. Only the viewer's own connection is ever
 * resolved, so a row never reveals another person's connection.
 *
 * "Always allow" sets the tool to Auto on that connection
 * ({@see McpApprovalAllowance}). The row offers it only while the connection
 * is the viewer's own and asks before this tool: set to Auto already, the tool
 * asked for another reason, and the click would change nothing.
 */
final readonly class McpApprovalConnection
{
    public function __construct(
        private McpServerConfigRepository $servers,
        private McpToolPermissions $permissions,
    ) {
    }

    /**
     * @param array<string, mixed> $row an approval row with at least `tool`; `canAlwaysAllow` only for a write
     *
     * @return array<string, mixed> the row, plus `connection` for an MCP tool of the viewer
     */
    public function decorate(array $row, int $viewerId): array
    {
        $tool = $row['tool'] ?? null;
        if (!is_string($tool) || 1 !== preg_match('/^mcp:(\d+):(.*)$/s', $tool, $match)) {
            return $row;
        }
        $serverId = (int) $match[1];
        $server = $serverId > 0 ? $this->servers->findByIdAndUser($serverId, $viewerId) : null;
        if (null === $server) {
            $row['canAlwaysAllow'] = false;

            return $row;
        }
        $row['connection'] = [
            'id' => $serverId,
            'name' => $server->getName(),
            'permissions_path' => McpPermissionsPath::for($serverId, $server->getUrl()),
        ];
        if (true === ($row['canAlwaysAllow'] ?? false)) {
            $row['canAlwaysAllow'] = PolicyOutcome::Approve === $this->permissions->outcome($server, $match[2], SideEffect::Write);
        }

        return $row;
    }
}
