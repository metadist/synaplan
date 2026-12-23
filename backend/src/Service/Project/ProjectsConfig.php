<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Repository\ConfigRepository;
use App\Service\Config\PositiveIntSetting;

/**
 * The switches of the projects feature. Off means every project route
 * answers 404 `feature_not_configured`, and a chat in a project is treated
 * as a plain chat (no pinned folder, no instructions).
 *
 * `PROJECTS.ENABLED` and `PROJECTS_ENABLED` have a third value, `admins`:
 * on for accounts with the admin level, off for everyone else. The board's
 * switch (`PROJECTS.BOARD_ENABLED`, `PROJECTS_BOARD_ENABLED`) has the same
 * three values. Whether one person has projects, or the board, is
 * {@see ProjectsAccess}.
 */
final readonly class ProjectsConfig
{
    public const GROUP = 'PROJECTS';
    public const ENABLED = 'ENABLED';
    public const MAX_SOURCES = 'MAX_SOURCES';
    public const INSTRUCTIONS_MAX_CHARS = 'INSTRUCTIONS_MAX_CHARS';
    public const BOARD_ENABLED = 'BOARD_ENABLED';
    public const MAX_ITEMS = 'MAX_ITEMS';
    public const BOARD_ITEMS_IN_PROMPT = 'BOARD_ITEMS_IN_PROMPT';
    public const BOARD_PROMPT_MAX_TOKENS = 'BOARD_PROMPT_MAX_TOKENS';
    public const NOTES_IN_PROMPT = 'NOTES_IN_PROMPT';
    public const NOTES_PROMPT_MAX_TOKENS = 'NOTES_PROMPT_MAX_TOKENS';

    public const DEFAULT_MAX_SOURCES = 500;
    public const DEFAULT_INSTRUCTIONS_MAX_CHARS = 4000;
    public const DEFAULT_MAX_ITEMS = 1000;
    public const DEFAULT_BOARD_ITEMS_IN_PROMPT = 40;
    public const DEFAULT_BOARD_PROMPT_MAX_TOKENS = 2000;
    public const DEFAULT_NOTES_IN_PROMPT = 100;
    public const DEFAULT_NOTES_PROMPT_MAX_TOKENS = 3000;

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
     * Who has the project board (items, `PROJECTS.BOARD_ENABLED`). It needs
     * projects and never reaches further than they do: with projects off
     * the board is off, and with projects for admins the board is for
     * admins at most. PROJECTS_BOARD_ENABLED pins it when it names a
     * position.
     */
    public function boardAudience(): ProjectsAudience
    {
        $projects = $this->audience();
        if (ProjectsAudience::Off === $projects) {
            return ProjectsAudience::Off;
        }
        $board = $this->read($this->boardEnvValue)
            ?? $this->read((string) $this->configRepository->getValue(0, self::GROUP, self::BOARD_ENABLED))
            ?? ProjectsAudience::Off;

        return ProjectsAudience::Everyone === $board ? $projects : $board;
    }

    /** Whether the board exists on this install, for someone. */
    public function isBoardEnabled(): bool
    {
        return ProjectsAudience::Off !== $this->boardAudience();
    }

    public function maxItems(): int
    {
        return $this->positiveInt(self::MAX_ITEMS, self::DEFAULT_MAX_ITEMS);
    }

    /** How many board items an answer in a project chat is told of (§0 #108). */
    public function boardItemsInPrompt(): int
    {
        return $this->positiveInt(self::BOARD_ITEMS_IN_PROMPT, self::DEFAULT_BOARD_ITEMS_IN_PROMPT);
    }

    /** The most tokens those items take in the prompt of an answer (§0 #108, G20). */
    public function boardPromptMaxTokens(): int
    {
        return $this->positiveInt(self::BOARD_PROMPT_MAX_TOKENS, self::DEFAULT_BOARD_PROMPT_MAX_TOKENS);
    }

    /** How many notes an answer in a project chat is told of, the newest first. */
    public function notesInPrompt(): int
    {
        return $this->positiveInt(self::NOTES_IN_PROMPT, self::DEFAULT_NOTES_IN_PROMPT);
    }

    /** The most tokens those notes take in the prompt of an answer. */
    public function notesPromptMaxTokens(): int
    {
        return $this->positiveInt(self::NOTES_PROMPT_MAX_TOKENS, self::DEFAULT_NOTES_PROMPT_MAX_TOKENS);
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

    private function positiveInt(string $setting, int $default): int
    {
        return PositiveIntSetting::read($this->configRepository, self::GROUP, $setting) ?? $default;
    }
}
