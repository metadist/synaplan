<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Repository\ConfigRepository;

/**
 * What a person shares through the hub, service by service: their MCP
 * connections and their own custom tools. Nothing is shared until they
 * choose a level.
 *
 * One BCONFIG row per shared service and person: group `HUB`, setting the
 * service key (`mcp:<connection id>`, `custom:<tool id>`), value `read` or
 * `all`; Off deletes the row. Changing one service never rewrites another,
 * so two changes at once cannot bring back a level the person took away.
 * Never an instance or group row: what a person shares is theirs.
 */
final readonly class HubSharing
{
    public const CONFIG_GROUP = 'HUB';
    public const KIND_MCP = 'mcp';
    public const KIND_CUSTOM = 'custom';

    /** @var list<string> */
    public const KINDS = [self::KIND_MCP, self::KIND_CUSTOM];

    public function __construct(
        private ConfigRepository $config,
    ) {
    }

    /**
     * The shared services of a person, by service key. Off is never listed.
     *
     * @return array<string, HubLevel>
     */
    public function levels(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }

        $levels = [];
        foreach ($this->config->ownValues($userId, self::CONFIG_GROUP) as $key => $value) {
            $level = HubLevel::tryFrom($value);
            if (self::isKey($key) && null !== $level && HubLevel::Off !== $level) {
                $levels[$key] = $level;
            }
        }

        return $levels;
    }

    public function levelOf(int $userId, string $kind, int $id): HubLevel
    {
        return $this->levels($userId)[self::key($kind, $id)] ?? HubLevel::Off;
    }

    /**
     * Stores one service's level. The caller checks that the service is the
     * person's own ({@see HubServices}).
     */
    public function set(int $userId, string $kind, int $id, HubLevel $level): void
    {
        $key = self::key($kind, $id);
        if (HubLevel::Off === $level) {
            $this->config->deleteValue($userId, self::CONFIG_GROUP, $key);

            return;
        }

        $this->config->upsertValue($userId, self::CONFIG_GROUP, $key, $level->value);
    }

    public static function key(string $kind, int $id): string
    {
        return $kind.':'.$id;
    }

    private static function isKey(string $key): bool
    {
        return 1 === preg_match('/^(mcp|custom):[1-9]\d*$/', $key);
    }
}
