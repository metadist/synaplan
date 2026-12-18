<?php

declare(strict_types=1);

namespace App\AI\Provider\Mistral;

use App\AI\Provider\ReasoningLevelCatalog;

/**
 * The `reasoning_effort` a Mistral chat request sends for models with levels.
 *
 * Mistral 5 Flash and Nano always think and accept only `low`, `high` and
 * `max`. Large 4 always thinks too and accepts only `low`, `medium` and
 * `high`. Any other name (`none`, `minimal`, and `medium` or `max` where the
 * model does not list it) is answered with HTTP 400, so a request only ever
 * carries a level the model lists. Thinking off and every image call send
 * the cheapest level.
 *
 * On Mistral 5 the level also fixes the sampling: those models answer HTTP
 * 400 to any `temperature` or `top_p` other than 1.0 and to any penalty
 * other than 0.0 ("controlled by reasoning_effort for this model"), so
 * {@see sampling()} drops temperature and the penalties. Large 4 still takes
 * all of them. MistralProvider never sends `top_p`.
 *
 * @see https://docs.mistral.ai/models/mistral-5-flash
 * @see https://docs.mistral.ai/models/mistral-5-nano
 * @see https://docs.mistral.ai/models/mistral-large-4-0
 */
final class MistralReasoning
{
    /** @var list<string> no off level: `low` thinks least */
    private const ALWAYS_THINKING = ['low', 'high', 'max'];

    /** @var list<string> no off level and no `max` */
    private const LARGE_4 = ['low', 'medium', 'high'];

    /**
     * Model id prefix (lowercase) => levels, cheapest first. Read live on
     * 2026-12-18: `none` and `medium` return HTTP 400 for both models and
     * for their `mistral-5-0-*` aliases. Each model is named on its own, so
     * a later Mistral 5 model with other levels does not inherit this list.
     * Large 4 (`mistral-large-4`, `mistral-large-4-0` and the alias
     * `mistral-large-latest`) answers `none`, `minimal` and `max` with HTTP
     * 400, read live the same day. Large 3's pinned id `mistral-large-2512`
     * rejects the parameter, so it has no entry.
     *
     * @var array<string, list<string>>
     */
    public const LEVELS = [
        'mistral-5-flash' => self::ALWAYS_THINKING,
        'mistral-5-0-flash' => self::ALWAYS_THINKING,
        'mistral-5-nano' => self::ALWAYS_THINKING,
        'mistral-5-0-nano' => self::ALWAYS_THINKING,
        'mistral-large-4' => self::LARGE_4,
        'mistral-large-latest' => self::LARGE_4,
    ];

    /**
     * Model id prefixes (lowercase) whose level also fixes the sampling.
     * Large 4 is not one: it takes temperature and penalties with any level
     * (read live on 2026-12-18).
     *
     * @var list<string>
     */
    private const LEVEL_CONTROLLED_SAMPLING_MODELS = ['mistral-5-flash', 'mistral-5-0-flash', 'mistral-5-nano', 'mistral-5-0-nano'];

    /**
     * Sampling fields the level controls, as Mistral names them. Read live on
     * 2026-12-18; `stop` and `random_seed` are still accepted.
     */
    private const LEVEL_CONTROLLED_SAMPLING = ['temperature', 'presence_penalty', 'frequency_penalty'];

    private function __construct()
    {
    }

    /**
     * The sampling fields the model still accepts.
     *
     * @param array<string, mixed> $fields Mistral wire names
     *
     * @return array<string, mixed>
     */
    public static function sampling(string $model, array $fields): array
    {
        $id = strtolower(trim($model));
        foreach (self::LEVEL_CONTROLLED_SAMPLING_MODELS as $prefix) {
            if (str_starts_with($id, $prefix)) {
                return array_diff_key($fields, array_flip(self::LEVEL_CONTROLLED_SAMPLING));
            }
        }

        return $fields;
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

    public static function lowest(string $model): ?string
    {
        return self::levels($model)[0] ?? null;
    }

    /**
     * An explicit level wins (clamped onto the model's list). Thinking off
     * sends the cheapest level. Thinking on, or no signal at all, sends the
     * catalog row's default when it names one, otherwise nothing, so the
     * upstream default applies.
     *
     * @param array<string, mixed> $options
     */
    public static function effortFor(string $model, array $options): ?string
    {
        $levels = self::levels($model);
        if (null === $levels) {
            return null;
        }

        $explicit = $options['reasoning_effort'] ?? null;
        if (is_string($explicit) && '' !== trim($explicit)) {
            return ReasoningLevelCatalog::clamp($levels, trim($explicit));
        }

        if (array_key_exists('reasoning', $options) && !self::isOn($options['reasoning'])) {
            return $levels[0];
        }

        $config = $options['modelConfig'] ?? null;

        return is_array($config) ? ReasoningLevelCatalog::authoredDefault($levels, $config) : null;
    }

    private static function isOn(mixed $reasoning): bool
    {
        if (is_array($reasoning)) {
            return [] !== $reasoning;
        }

        return (bool) $reasoning;
    }
}
