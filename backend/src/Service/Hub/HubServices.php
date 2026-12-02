<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Entity\CustomTool;
use App\Entity\McpServerConfig;
use App\Entity\User;
use App\Repository\CustomToolRepository;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Tool\ToolsConfig;

/**
 * The services a person may share through the hub, with what they share.
 *
 * Only their own: the MCP connections they added and the custom tools they
 * wrote. The built-in server of the paired cloud is listed but cannot be
 * shared: it runs with the person's browser sign-in, which a hub client
 * does not have, and relaying the client's own token would be token
 * passthrough.
 *
 * @phpstan-type HubServiceRow array{kind: string, id: int, name: string, enabled: bool, shareable: bool, level: string, tools: int|null, note: string|null}
 */
final readonly class HubServices
{
    public const NOTE_BROWSER_ONLY = 'browser_only';
    public const NOTE_DISABLED = 'disabled';

    public function __construct(
        private McpServerConfigRepository $servers,
        private CustomToolRepository $customTools,
        private McpToolRegistry $toolRegistry,
        private HubSharing $sharing,
        private ToolsConfig $toolsConfig,
    ) {
    }

    /**
     * @return list<HubServiceRow>
     */
    public function list(User $user): array
    {
        $userId = (int) $user->getId();
        $levels = $this->sharing->levels($userId);
        $rows = [];
        foreach ($this->servers->findByUser($userId) as $server) {
            $rows[] = $this->connectionRow($server, $levels);
        }
        if ($this->toolsConfig->isCustomHttpEnabled($userId)) {
            foreach ($this->customTools->findByOwner($userId) as $tool) {
                $rows[] = $this->customToolRow($tool, $levels);
            }
        }

        return $rows;
    }

    /**
     * Shares one of the person's services at $level, and returns its row.
     *
     * @return HubServiceRow
     *
     * @throws HubServiceNotFoundException     when the service is not theirs
     * @throws HubServiceNotShareableException when it cannot be relayed
     */
    public function share(User $user, string $kind, int $id, HubLevel $level): array
    {
        $userId = (int) $user->getId();
        $row = match ($kind) {
            HubSharing::KIND_MCP => $this->ownConnectionRow($userId, $id),
            HubSharing::KIND_CUSTOM => $this->ownCustomToolRow($userId, $id),
            default => null,
        };
        if (null === $row) {
            throw new HubServiceNotFoundException($kind, $id);
        }
        if (!$row['shareable'] && HubLevel::Off !== $level) {
            throw new HubServiceNotShareableException($kind, $id, (string) $row['note']);
        }
        $this->sharing->set($userId, $kind, $id, $level);
        $row['level'] = $level->value;

        return $row;
    }

    /**
     * @return HubServiceRow|null
     */
    private function ownConnectionRow(int $userId, int $id): ?array
    {
        $server = $this->servers->findByIdAndUser($id, $userId);

        return $server instanceof McpServerConfig ? $this->connectionRow($server, $this->sharing->levels($userId)) : null;
    }

    /**
     * @return HubServiceRow|null
     */
    private function ownCustomToolRow(int $userId, int $id): ?array
    {
        if (!$this->toolsConfig->isCustomHttpEnabled($userId)) {
            return null;
        }
        $tool = $this->customTools->findOneForOwner($id, $userId);

        return $tool instanceof CustomTool ? $this->customToolRow($tool, $this->sharing->levels($userId)) : null;
    }

    /**
     * @param array<string, HubLevel> $levels
     *
     * @return HubServiceRow
     */
    private function connectionRow(McpServerConfig $server, array $levels): array
    {
        $id = (int) $server->getId();
        $shareable = !$server->isOidc();
        $note = $shareable ? ($server->isEnabled() ? null : self::NOTE_DISABLED) : self::NOTE_BROWSER_ONLY;
        $cached = $this->toolRegistry->cachedToolsFor($server);

        return [
            'kind' => HubSharing::KIND_MCP,
            'id' => $id,
            'name' => $server->getName(),
            'enabled' => $server->isEnabled(),
            'shareable' => $shareable,
            'level' => ($shareable ? ($levels[HubSharing::key(HubSharing::KIND_MCP, $id)] ?? HubLevel::Off) : HubLevel::Off)->value,
            'tools' => null === $cached ? null : count($cached),
            'note' => $note,
        ];
    }

    /**
     * @param array<string, HubLevel> $levels
     *
     * @return HubServiceRow
     */
    private function customToolRow(CustomTool $tool, array $levels): array
    {
        $id = (int) $tool->getId();

        return [
            'kind' => HubSharing::KIND_CUSTOM,
            'id' => $id,
            'name' => $tool->getTitle(),
            'enabled' => $tool->isEnabled(),
            'shareable' => true,
            'level' => ($levels[HubSharing::key(HubSharing::KIND_CUSTOM, $id)] ?? HubLevel::Off)->value,
            'tools' => 1,
            'note' => $tool->isEnabled() ? null : self::NOTE_DISABLED,
        ];
    }
}
