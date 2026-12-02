<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Repository\ConfigRepository;

/**
 * What a person shares through the hub, service by service: their MCP
 * connections and their own custom tools. Nothing is shared until they
 * choose a level.
 *
 * One BCONFIG row per person (`HUB` / `SHARING`): a JSON object from the
 * service key (`mcp:<connection id>`, `custom:<tool id>`) to `read` or
 * `all`. Never an instance or group row: what a person shares is theirs.
 */
final readonly class HubSharing
{
    public const CONFIG_GROUP = 'HUB';
    public const SETTING = 'SHARING';
    public const KIND_MCP = 'mcp';
    public const KIND_CUSTOM = 'custom';

    /** @var list<string> */
    public const KINDS = [self::KIND_MCP, self::KIND_CUSTOM];

    private const MAX_ENTRIES = 500;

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
        $raw = $this->config->getValue($userId, self::CONFIG_GROUP, self::SETTING);
        $decoded = is_string($raw) && '' !== $raw ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [];
        }

        $levels = [];
        foreach ($decoded as $key => $value) {
            $level = is_string($value) ? HubLevel::tryFrom($value) : null;
            if (is_string($key) && self::isKey($key) && null !== $level && HubLevel::Off !== $level) {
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
        $levels = $this->levels($userId);
        $key = self::key($kind, $id);
        unset($levels[$key]);
        if (HubLevel::Off !== $level) {
            $levels[$key] = $level;
        }
        if ([] === $levels) {
            $this->config->deleteValue($userId, self::CONFIG_GROUP, self::SETTING);

            return;
        }

        $stored = array_map(static fn (HubLevel $kept): string => $kept->value, array_slice($levels, -self::MAX_ENTRIES, null, true));
        $this->config->setValue($userId, self::CONFIG_GROUP, self::SETTING, json_encode($stored, \JSON_THROW_ON_ERROR));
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
