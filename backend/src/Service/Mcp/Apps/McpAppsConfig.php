<?php

declare(strict_types=1);

namespace App\Service\Mcp\Apps;

use App\Entity\McpServerConfig;
use App\Model\Mcp\McpViewChannel;
use App\Repository\ConfigRepository;

/**
 * Interactive views of MCP servers (MCP Apps).
 *
 * The switch reads the environment value (MCP_APPS_ENABLED, wired with the
 * module that owns it), then the global row MCP_APPS.ENABLED, and is off
 * when neither is set. {@see viewsShownFor()} is the one answer to whether a
 * server is told that its views are shown.
 */
final readonly class McpAppsConfig
{
    public const GROUP = 'MCP_APPS';
    public const ENABLED = 'ENABLED';
    public const CONNECTIONS = 'CONNECTIONS';
    public const ENV_ENABLED = 'MCP_APPS_ENABLED';

    private const ON = ['1', 'true', 'on', 'yes'];
    private const OFF = ['0', 'false', 'off', 'no', 'disabled'];

    public function __construct(
        private ConfigRepository $configRepository,
        private ?string $envEnabled = null,
    ) {
    }

    /**
     * True or false when MCP_APPS_ENABLED pins the switch, otherwise null.
     */
    public function envOverride(): ?bool
    {
        return self::flag($this->envEnabled ?? '');
    }

    public function isEnabled(): bool
    {
        return $this->envOverride()
            ?? self::flag($this->configRepository->getValue(0, self::GROUP, self::ENABLED) ?? '')
            ?? false;
    }

    /**
     * Whether the server is told, for this person and caller, that its views
     * are shown: the switch is on, the caller can show a view, and the
     * person has not switched views off for this connection (row
     * MCP_APPS.CONNECTIONS of the person, JSON `{"<serverId>": bool}`).
     */
    public function viewsShownFor(int $userId, McpServerConfig $server, McpViewChannel $channel): bool
    {
        if (!$channel->rendersViews() || $userId < 1 || !$this->isEnabled()) {
            return false;
        }
        $stored = $this->configRepository->getValue($userId, self::GROUP, self::CONNECTIONS);
        $switches = null !== $stored ? json_decode($stored, true) : null;
        $switch = is_array($switches) ? ($switches[(string) $server->getId()] ?? null) : null;

        return false !== $switch;
    }

    private static function flag(string $value): ?bool
    {
        $normalized = strtolower(trim($value));
        if (in_array($normalized, self::ON, true)) {
            return true;
        }

        return in_array($normalized, self::OFF, true) ? false : null;
    }
}
