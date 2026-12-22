<?php

declare(strict_types=1);

namespace App\Service\Tool\Policy;

use App\Repository\ConfigRepository;
use App\Service\Multitask\Plan\Capability;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;

/**
 * What a person decided for each skill that sends or saves outside the chat:
 * ask first, always allow, or off. Kept on their own BCONFIG row
 * `TOOLS.SKILL_POLICY` as `{"<capability>": "auto|approve|block"}`.
 *
 * `CONFIG_TOOLS_SKILL_POLICY` pins the same map for every account: a pinned
 * instance decides for its people, and the Skills page shows the choice as
 * locked.
 */
final readonly class SkillChoices
{
    public const CONFIG_KEY = 'SKILL_POLICY';

    private const SKILL_PREFIX = 'skill:';

    /**
     * Skills a person decides on. `mcp_action` is not here: its tools are
     * decided per connection, on the connection's own page.
     */
    private const SWITCHABLE = [
        Capability::CalendarEvent,
        Capability::EmailMe,
        Capability::SaveToFolder,
        Capability::SaveToNotion,
    ];

    public function __construct(
        private ConfigRepository $configRepository,
    ) {
    }

    public static function isSwitchable(string $capability): bool
    {
        return in_array(Capability::tryFrom($capability), self::SWITCHABLE, true);
    }

    /** The capability behind a registry tool, when a person decides on it. */
    public static function capabilityOf(ToolDescriptor $tool): ?string
    {
        return ToolSource::Skill === $tool->source ? self::capabilityOfName($tool->name) : null;
    }

    public static function capabilityOfName(string $toolName): ?string
    {
        if (!str_starts_with($toolName, self::SKILL_PREFIX)) {
            return null;
        }
        $capability = substr($toolName, strlen(self::SKILL_PREFIX));

        return self::isSwitchable($capability) ? $capability : null;
    }

    /**
     * The registry tool of a skill a person decides on, built from its name
     * alone. The policy reads only its name, its source and its class, so a
     * check that needs no more does not load the registry, which asks every
     * connected MCP server for its tools.
     */
    public static function toolFor(string $capability): ToolDescriptor
    {
        return new ToolDescriptor(
            self::SKILL_PREFIX.$capability,
            $capability,
            '',
            [],
            SideEffect::Write,
            ToolSource::Skill,
            0,
            meta: ['capability' => $capability],
        );
    }

    /** Whether the environment decides for every account. */
    public function isPinned(): bool
    {
        return null !== $this->configRepository->pinned(ToolsConfig::CONFIG_GROUP, self::CONFIG_KEY);
    }

    public function outcomeFor(int $userId, string $capability): ?PolicyOutcome
    {
        return $this->all($userId)[$capability] ?? null;
    }

    /**
     * @return array<string, PolicyOutcome> capability => choice, only what was decided
     */
    public function all(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $decoded = json_decode($this->configRepository->getValue($userId, ToolsConfig::CONFIG_GROUP, self::CONFIG_KEY) ?? '{}', true);
        if (!is_array($decoded)) {
            return [];
        }
        $choices = [];
        foreach ($decoded as $capability => $raw) {
            $outcome = is_string($raw) ? PolicyOutcome::tryFrom($raw) : null;
            if (is_string($capability) && null !== $outcome && self::isSwitchable($capability)) {
                $choices[$capability] = $outcome;
            }
        }

        return $choices;
    }

    public function set(int $userId, string $capability, PolicyOutcome $outcome): void
    {
        if (!self::isSwitchable($capability)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a skill a person decides on.', $capability));
        }
        $choices = array_map(static fn (PolicyOutcome $choice): string => $choice->value, $this->all($userId));
        $choices[$capability] = $outcome->value;
        ksort($choices);
        $this->configRepository->setValue(
            $userId,
            ToolsConfig::CONFIG_GROUP,
            self::CONFIG_KEY,
            json_encode($choices, \JSON_THROW_ON_ERROR),
        );
    }
}
