<?php

declare(strict_types=1);

namespace App\Service\Multitask\Plan;

/**
 * A written plan, from the model or from a saved task, names a file only by a
 * reference such as `$n1.file` or `$message.files`. The description behind it,
 * with the path of the file, comes from the step that made the file. A path
 * that is written into the plan itself is dropped, because no later step can
 * tell the two apart.
 */
final class PlanFileReferences
{
    /** Their inputs are arguments for another system, where `path` is an ordinary name. */
    private const ARGUMENT_STEPS = [
        Capability::McpFetch,
        Capability::McpAction,
        Capability::ToolCall,
        Capability::OutboundWebhook,
        Capability::Condition,
    ];

    private const FILE_KEYS = ['path', 'local_path'];

    /** What a finished research run hands to its step. */
    private const HANDED_OVER = ['research_report', 'research_files', 'research_failed'];

    /**
     * @param array<string, mixed> $inputs
     *
     * @return array<string, mixed>
     */
    public static function inputs(Capability $capability, array $inputs): array
    {
        if (in_array($capability, self::ARGUMENT_STEPS, true)) {
            return $inputs;
        }

        return array_map(static fn (mixed $value): mixed => is_array($value) ? self::withoutWrittenPaths($value) : $value, $inputs);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function params(array $params): array
    {
        return array_diff_key($params, array_flip(self::HANDED_OVER));
    }

    /**
     * The rest of the entry stays, so a step that was asked for a certain file
     * says that it is missing instead of picking another one.
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function withoutWrittenPaths(array $value): array
    {
        $kept = [];
        foreach ($value as $key => $item) {
            if (in_array($key, self::FILE_KEYS, true) && !self::isFileReference($item)) {
                continue;
            }
            $kept[$key] = is_array($item) ? self::withoutWrittenPaths($item) : $item;
        }

        return $kept;
    }

    /** `{"path": "$n1.file"}` still hands over what the step before made. */
    private static function isFileReference(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match('/^\$(?:message\.files|[A-Za-z0-9_]+\.files?)$/D', $value);
    }
}
