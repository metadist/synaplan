<?php

declare(strict_types=1);

namespace App\AI\Provider\Hetzner;

use App\AI\Provider\ReasoningLevelCatalog;

/**
 * The `reasoning_effort` a Hetzner chat request sends.
 *
 * Hetzner's models disagree on the level names and on what an unknown one
 * does: GLM silently runs its most expensive level (`max`, also its default),
 * Qwen answers HTTP 400. So a request only ever carries a level the model
 * lists, and a model that thinks by default gets the catalog row's level
 * instead of the upstream default when the caller sends no signal.
 *
 * @see https://docs.hetzner.com/ai/inference-api/api-usage/text-generation/
 */
final class HetznerReasoning
{
    /**
     * Model id prefix (lowercase) => levels, cheapest first. Read live on
     * 2026-12-16: Qwen answers `minimal`, `medium` and `max` with HTTP 400;
     * GLM takes every name and runs an unknown one at `max`. GLM has no off
     * level; `low` thinks least.
     *
     * @var array<string, list<string>>
     */
    public const LEVELS = [
        'zai-org/glm-5' => ['low', 'high', 'max'],
        'qwen/qwen4' => ['none', 'low', 'high', 'xhigh'],
        'aleph-alpha/bienenelfe' => ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'],
    ];

    /** Used when thinking is on and the row names no level of its own. */
    private const THINKING_ON = 'high';

    /**
     * Model id prefixes (lowercase) whose upstream default is their most
     * expensive level. A call without any signal, such as a chat loop step or
     * a title, gets {@see THINKING_ON} for them instead.
     *
     * @var list<string>
     */
    private const MAX_BY_DEFAULT = ['zai-org/glm-5'];

    private function __construct()
    {
    }

    /**
     * @return list<string>|null cheapest first, or null for a model without levels
     */
    public static function levels(string $model): ?array
    {
        $id = strtolower(trim($model));
        foreach (self::LEVELS as $prefix => $levels) {
            if (str_starts_with($id, $prefix)) {
                return $levels;
            }
        }

        return null;
    }

    private static function maxByDefault(string $model): bool
    {
        $id = strtolower(trim($model));
        foreach (self::MAX_BY_DEFAULT as $prefix) {
            if (str_starts_with($id, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public static function lowest(string $model): ?string
    {
        return self::levels($model)[0] ?? null;
    }

    /**
     * An explicit level wins (clamped onto the model's list). Then the
     * Thinking toggle: off is the cheapest level, on is the row's default or
     * `high`. No signal at all sends the row's default, or `high` for a model
     * that would fall back to `max` (GLM), so a chat loop step does not think
     * at the most expensive level.
     *
     * @param array<string, mixed> $options
     */
    public static function effortFor(string $model, array $options): ?string
    {
        $levels = self::levels($model);
        if (null === $levels) {
            return null;
        }

        $features = $options['modelFeatures'] ?? null;
        if (is_array($features) && !in_array('reasoning', $features, true)) {
            return null;
        }

        $explicit = $options['reasoning_effort'] ?? null;
        if (is_string($explicit) && '' !== trim($explicit)) {
            return ReasoningLevelCatalog::clamp($levels, trim($explicit));
        }

        $rowDefault = self::rowDefault($options, $levels);
        if (!array_key_exists('reasoning', $options)) {
            return $rowDefault ?? (self::maxByDefault($model) ? ReasoningLevelCatalog::clamp($levels, self::THINKING_ON) : null);
        }

        if (!self::isOn($options['reasoning'])) {
            return $levels[0];
        }

        return $rowDefault ?? ReasoningLevelCatalog::clamp($levels, self::THINKING_ON);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $levels
     */
    private static function rowDefault(array $options, array $levels): ?string
    {
        $config = $options['modelConfig'] ?? null;
        if (!is_array($config)) {
            return null;
        }

        return ReasoningLevelCatalog::authoredDefault($levels, $config);
    }

    private static function isOn(mixed $reasoning): bool
    {
        if (is_array($reasoning)) {
            return [] !== $reasoning;
        }

        return (bool) $reasoning;
    }
}
