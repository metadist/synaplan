<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Hub;

use App\Repository\ConfigRepository;

/**
 * A config repository over an in-memory row map, as far as the hub reads and
 * writes it: one row per owner, group and setting.
 */
trait ConfigRowsTrait
{
    /** @var array<string, string> owner|group|setting => value */
    private array $configRows = [];

    private function configOverRows(): ConfigRepository
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(fn (int $owner, string $group, string $setting): ?string => $this->configRows["$owner|$group|$setting"] ?? null);
        $config->method('ownValues')->willReturnCallback(function (int $owner, string $group): array {
            $values = [];
            foreach ($this->configRows as $key => $value) {
                [$rowOwner, $rowGroup, $setting] = explode('|', $key, 3);
                if ((string) $owner === $rowOwner && $group === $rowGroup) {
                    $values[$setting] = $value;
                }
            }

            return $values;
        });
        $config->method('upsertValue')->willReturnCallback(function (int $owner, string $group, string $setting, string $value): void {
            $this->configRows["$owner|$group|$setting"] = $value;
        });
        $config->method('deleteValue')->willReturnCallback(function (int $owner, string $group, string $setting): bool {
            $had = isset($this->configRows["$owner|$group|$setting"]);
            unset($this->configRows["$owner|$group|$setting"]);

            return $had;
        });

        return $config;
    }

    /**
     * Replaces what a person shares through the hub.
     *
     * @param array<string, string> $levels service key => level
     */
    private function shareRows(int $owner, array $levels): void
    {
        foreach (array_keys($this->configRows) as $key) {
            if (str_starts_with($key, $owner.'|HUB|')) {
                unset($this->configRows[$key]);
            }
        }
        foreach ($levels as $service => $level) {
            $this->configRows["$owner|HUB|$service"] = $level;
        }
    }
}
