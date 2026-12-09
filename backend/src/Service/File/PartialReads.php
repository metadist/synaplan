<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * What one extraction chain has learned while it runs: the fullest partial
 * read so far, how many pages or slides a step counted, and when the chain
 * started. One per chain run.
 *
 * @phpstan-import-type Pair from PartialRead
 * @phpstan-import-type Step from PartialRead
 * @phpstan-import-type Count from PartialRead
 */
final class PartialReads
{
    /** @var Pair|null */
    private ?array $best = null;

    /** @var Count|null */
    private ?array $counted = null;

    public function __construct(
        private readonly int $startedNs,
    ) {
    }

    /**
     * A usable read exists and the chain has used its time: later steps are
     * skipped. Without a usable read the chain keeps trying.
     */
    public function outOfTime(int $nowNs): bool
    {
        return null !== $this->best && PartialRead::overBudget($this->startedNs, $nowNs);
    }

    /**
     * The step as the chain should treat it. A step that passed without a
     * page count is checked against what an earlier step counted
     * ({@see PartialRead::recheck()}); a rejected step leaves its count and,
     * when its text is usable, its read behind. A read that could not count
     * the pages is kept with the total an earlier step counted.
     *
     * @param Step $step
     *
     * @return Step
     */
    public function judge(array $step): array
    {
        $step = PartialRead::recheck($this->counted, $step);
        $this->counted = PartialRead::counted($this->counted, $step);
        if (!$step['passed'] && isset($step['pair'])) {
            $this->best = PartialRead::better($this->best, PartialRead::withKnownTotal($this->counted, $step['pair']));
        }

        return $step;
    }

    public function hasOne(): bool
    {
        return null !== $this->best;
    }

    /**
     * The fullest partial read as the chain's result, or null when no step
     * returned usable text.
     *
     * @param list<array{key: string, verdict: string, ms: int}> $attempts
     *
     * @return Pair|null
     */
    public function result(array $attempts): ?array
    {
        return null === $this->best ? null : PartialRead::finish($this->best, $attempts);
    }
}
