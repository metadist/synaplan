<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Repository\ConfigRepository;

/**
 * The switches of the projects feature. Off means every project route
 * answers 404 `feature_not_configured`, and a chat in a project is treated
 * as a plain chat (no pinned folder, no instructions).
 *
 * `PROJECTS.ENABLED` and `PROJECTS_ENABLED` have a third value, `admins`:
 * on for accounts with the admin level, off for everyone else. Whether one
 * person has projects is {@see ProjectsAccess}.
 */
final readonly class ProjectsConfig
{
    public const GROUP = 'PROJECTS';
    public const ENABLED = 'ENABLED';
    public const MAX_SOURCES = 'MAX_SOURCES';
    public const INSTRUCTIONS_MAX_CHARS = 'INSTRUCTIONS_MAX_CHARS';
    public const BOARD_ENABLED = 'BOARD_ENABLED';
    public const MAX_ITEMS = 'MAX_ITEMS';

    public const DEFAULT_MAX_SOURCES = 500;
    public const DEFAULT_INSTRUCTIONS_MAX_CHARS = 4000;
    public const DEFAULT_MAX_ITEMS = 1000;

    private const ON = ['1', 'true', 'on', 'yes'];
    private const OFF = ['0', 'false', 'off', 'no'];
    private const ADMINS = ['admins', 'admin'];

    public function __construct(
        private ConfigRepository $configRepository,
        private string $envValue = '',
        private string $boardEnvValue = '',
    ) {
    }

    /**
     * Null when PROJECTS_ENABLED does not pin the switch.
     */
    public function envOverride(): ?bool
    {
        $pinned = $this->read($this->envValue);

        return null === $pinned ? null : ProjectsAudience::Off !== $pinned;
    }

    /**
     * The variable when it names a position, else the stored row. A value
     * that names none is off.
     */
    public function audience(): ProjectsAudience
    {
        return $this->read($this->envValue)
            ?? $this->read((string) $this->configRepository->getValue(0, self::GROUP, self::ENABLED))
            ?? ProjectsAudience::Off;
    }

    /**
     * Whether the feature exists on this install, for someone. Who has it
     * is {@see ProjectsAccess}.
     */
    public function isEnabled(): bool
    {
        return ProjectsAudience::Off !== $this->audience();
    }

    /**
     * The project board (items, `PROJECTS.BOARD_ENABLED`). It needs projects:
     * with projects off the board is off too. PROJECTS_BOARD_ENABLED pins it.
     */
    public function isBoardEnabled(): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        return $this->pinned($this->boardEnvValue) ?? $this->storedOn(self::BOARD_ENABLED);
    }

    public function maxItems(): int
    {
        return $this->positiveInt(self::MAX_ITEMS, self::DEFAULT_MAX_ITEMS);
    }

    /**
     * An admin may lower the number of files a project holds, never raise it
     * above the default the files list is measured for (G31).
     */
    public function maxSources(): int
    {
        return min($this->positiveInt(self::MAX_SOURCES, self::DEFAULT_MAX_SOURCES), self::DEFAULT_MAX_SOURCES);
    }

    public function instructionsMaxChars(): int
    {
        return $this->positiveInt(self::INSTRUCTIONS_MAX_CHARS, self::DEFAULT_INSTRUCTIONS_MAX_CHARS);
    }

    private function read(string $value): ?ProjectsAudience
    {
        $value = strtolower(trim($value));
        if (\in_array($value, self::ADMINS, true)) {
            return ProjectsAudience::Admins;
        }
        if (\in_array($value, self::ON, true)) {
            return ProjectsAudience::Everyone;
        }

        return \in_array($value, self::OFF, true) ? ProjectsAudience::Off : null;
    }

    private function pinned(string $envValue): ?bool
    {
        $env = strtolower(trim($envValue));
        if (\in_array($env, self::ON, true)) {
            return true;
        }

        return \in_array($env, self::OFF, true) ? false : null;
    }

    private function storedOn(string $setting): bool
    {
        $stored = $this->configRepository->getValue(0, self::GROUP, $setting);

        return null !== $stored && \in_array(strtolower(trim($stored)), self::ON, true);
    }

    private function positiveInt(string $setting, int $default): int
    {
        $stored = $this->configRepository->getValue(0, self::GROUP, $setting);
        $value = null === $stored ? 0 : (int) $stored;

        return $value > 0 ? $value : $default;
    }
}
