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
 * `PROJECTS.ENABLED` and `PROJECTS_ENABLED` have two values between on and
 * off. `admins`: on for accounts with the admin level, off for everyone
 * else. `paid`: on for accounts on a paid plan and for administrators, off
 * for an account that pays nothing. The board's switch
 * (`PROJECTS.BOARD_ENABLED`, `PROJECTS_BOARD_ENABLED`) has the same four
 * values, and so have the one for calendar files and the subscription
 * (`PROJECTS.CALENDAR_FEED_ENABLED`, `PROJECTS_CALENDAR_FEED_ENABLED`) and
 * the export's (`PROJECTS.EXPORT_ENABLED`, `PROJECTS_EXPORT_ENABLED`) and
 * the one for writing together in a project chat
 * (`PROJECTS.SHARING_ENABLED`, `PROJECTS_SHARING_ENABLED`).
 * Whether one person has projects, the board, the calendar or the export is
 * {@see ProjectsAccess}.
 */
final readonly class ProjectsConfig
{
    public const GROUP = 'PROJECTS';
    public const ENABLED = 'ENABLED';
    public const MAX_SOURCES = 'MAX_SOURCES';
    public const INSTRUCTIONS_MAX_CHARS = 'INSTRUCTIONS_MAX_CHARS';
    public const BOARD_ENABLED = 'BOARD_ENABLED';
    public const CALENDAR_FEED_ENABLED = 'CALENDAR_FEED_ENABLED';
    public const CALENDAR_FILE_MAX_EVENTS = 'CALENDAR_FILE_MAX_EVENTS';
    public const SHARING_ENABLED = 'SHARING_ENABLED';
    public const MAX_ITEMS = 'MAX_ITEMS';
    public const BOARD_ITEMS_IN_PROMPT = 'BOARD_ITEMS_IN_PROMPT';
    public const BOARD_PROMPT_MAX_TOKENS = 'BOARD_PROMPT_MAX_TOKENS';
    public const NOTES_PROMPT_MAX_TOKENS = 'NOTES_PROMPT_MAX_TOKENS';
    public const EXPORT_ENABLED = 'EXPORT_ENABLED';
    public const EXPORT_MAX_MB = 'EXPORT_MAX_MB';

    public const DEFAULT_INSTRUCTIONS_MAX_CHARS = 4000;
    public const DEFAULT_BOARD_ITEMS_IN_PROMPT = 40;
    public const DEFAULT_BOARD_PROMPT_MAX_TOKENS = 2000;
    public const DEFAULT_CALENDAR_FILE_MAX_EVENTS = 500;

    private const ON = ['1', 'true', 'on', 'yes'];
    private const OFF = ['0', 'false', 'off', 'no'];
    private const ADMINS = ['admins', 'admin'];
    private const PAID = ['paid'];

    public function __construct(
        private ConfigRepository $configRepository,
        private string $envValue = '',
        private string $boardEnvValue = '',
        private string $calendarEnvValue = '',
        private string $exportEnvValue = '',
        private string $sharingEnvValue = '',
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
     * the board is off, with projects for admins the board is for admins
     * at most, and with projects for paid plans the board is for paid
     * plans at most. PROJECTS_BOARD_ENABLED pins it when it names a
     * position.
     */
    public function boardAudience(): ProjectsAudience
    {
        return $this->withinProjects($this->boardEnvValue, self::BOARD_ENABLED);
    }

    /** Whether the board exists on this install, for someone. */
    public function isBoardEnabled(): bool
    {
        return ProjectsAudience::Off !== $this->boardAudience();
    }

    /**
     * Who can take a date of the board as a calendar file
     * (`PROJECTS.CALENDAR_FEED_ENABLED`). Off by default. It needs the
     * board and never reaches further than it does.
     * PROJECTS_CALENDAR_FEED_ENABLED pins it when it names a position.
     */
    public function calendarAudience(): ProjectsAudience
    {
        $board = $this->boardAudience();
        if (ProjectsAudience::Off === $board) {
            return ProjectsAudience::Off;
        }
        $calendar = $this->read($this->calendarEnvValue)
            ?? $this->read((string) $this->configRepository->getValue(0, self::GROUP, self::CALENDAR_FEED_ENABLED))
            ?? ProjectsAudience::Off;

        return $board->narrowerOf($calendar);
    }

    /** Whether calendar files exist on this install, for someone. */
    public function isCalendarEnabled(): bool
    {
        return ProjectsAudience::Off !== $this->calendarAudience();
    }

    /** The most events a calendar file may hold: it comes from outside, and a larger one is refused before it is read. */
    public function calendarFileMaxEvents(): int
    {
        return $this->positiveInt(self::CALENDAR_FILE_MAX_EVENTS, self::DEFAULT_CALENDAR_FILE_MAX_EVENTS);
    }

    /**
     * Who can take a project along as one ZIP (`PROJECTS.EXPORT_ENABLED`).
     * Like the board, it never reaches further than projects do.
     */
    public function exportAudience(): ProjectsAudience
    {
        return $this->withinProjects($this->exportEnvValue, self::EXPORT_ENABLED);
    }

    /** Whether the export exists on this install, for someone. */
    public function isExportEnabled(): bool
    {
        return ProjectsAudience::Off !== $this->exportAudience();
    }

    /**
     * The most bytes of files one export holds, when the operator sets a
     * limit in megabytes. Null, the default: a project of any size (§0 #152).
     */
    public function exportMaxBytes(): ?int
    {
        $megabytes = PositiveIntSetting::read($this->configRepository, self::GROUP, self::EXPORT_MAX_MB);

        return null === $megabytes ? null : $megabytes * 1024 * 1024;
    }

    /**
     * Whose project chats other people can write in
     * (`PROJECTS.SHARING_ENABLED`). The owner of the chat needs it, the
     * people they invite do not. Never wider than projects, like the board.
     */
    public function sharingAudience(): ProjectsAudience
    {
        return $this->withinProjects($this->sharingEnvValue, self::SHARING_ENABLED);
    }

    /** Whether writing together exists on this install, for someone. */
    public function isSharingEnabled(): bool
    {
        return ProjectsAudience::Off !== $this->sharingAudience();
    }

    /**
     * The most items the board of one project holds, when the operator sets
     * a limit. Null, the default: as many as the person needs (§0 #219).
     */
    public function maxItems(): ?int
    {
        return PositiveIntSetting::read($this->configRepository, self::GROUP, self::MAX_ITEMS);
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

    /**
     * The most tokens the notes take in the prompt of an answer, when the
     * operator sets a limit, for example for the cost. Null, the default:
     * only the answering model's context window limits them
     * ({@see Board\ProjectNotes}).
     */
    public function notesPromptMaxTokens(): ?int
    {
        return PositiveIntSetting::read($this->configRepository, self::GROUP, self::NOTES_PROMPT_MAX_TOKENS);
    }

    /**
     * The most files one project holds, when the operator sets a limit.
     * Null, the default: as many as the person needs (§0 #219).
     */
    public function maxSources(): ?int
    {
        return PositiveIntSetting::read($this->configRepository, self::GROUP, self::MAX_SOURCES);
    }

    public function instructionsMaxChars(): int
    {
        return $this->positiveInt(self::INSTRUCTIONS_MAX_CHARS, self::DEFAULT_INSTRUCTIONS_MAX_CHARS);
    }

    /** A part of the projects feature with a switch of its own, off unless something names a position. */
    private function withinProjects(string $envValue, string $setting): ProjectsAudience
    {
        $projects = $this->audience();
        if (ProjectsAudience::Off === $projects) {
            return ProjectsAudience::Off;
        }
        $part = $this->read($envValue)
            ?? $this->read((string) $this->configRepository->getValue(0, self::GROUP, $setting))
            ?? ProjectsAudience::Off;

        return $projects->narrowerOf($part);
    }

    private function read(string $value): ?ProjectsAudience
    {
        $value = strtolower(trim($value));
        if (\in_array($value, self::ADMINS, true)) {
            return ProjectsAudience::Admins;
        }
        if (\in_array($value, self::PAID, true)) {
            return ProjectsAudience::Paid;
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
