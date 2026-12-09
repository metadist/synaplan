<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * What a listed model can do, in the words the catalog uses: tasks are
 * `BTAG` values (`chat`, `pic2text`, `vectorize`), features are `features`
 * entries of the row (`tool_use`, `vision`, `reasoning`, `structured_output`).
 */
final readonly class ListedCapabilities
{
    /** The order reasoning efforts are shown in, lowest first. */
    private const EFFORT_ORDER = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    /**
     * @param list<string> $tasks
     * @param list<string> $features
     * @param list<string> $reasoningLevels lowest first
     */
    public function __construct(
        public array $tasks,
        public array $features,
        public ?int $contextWindow = null,
        public ?int $maxOutput = null,
        public array $reasoningLevels = [],
        public ?string $reasoningDefault = null,
    ) {
    }

    public function hasTask(string $task): bool
    {
        return in_array($task, $this->tasks, true);
    }

    public function hasFeature(string $feature): bool
    {
        return in_array($feature, $this->features, true);
    }

    /**
     * Sort the effort names a source lists, lowest first; names outside the
     * known scale keep their listed order after the known ones.
     *
     * @param list<string> $levels
     *
     * @return list<string>
     */
    public static function orderEfforts(array $levels): array
    {
        $known = array_values(array_filter(self::EFFORT_ORDER, static fn (string $level): bool => in_array($level, $levels, true)));
        $unknown = array_values(array_filter($levels, static fn (string $level): bool => !in_array($level, self::EFFORT_ORDER, true)));

        return array_values(array_unique([...$known, ...$unknown]));
    }
}
