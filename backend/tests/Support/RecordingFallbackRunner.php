<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;

/**
 * A step that can run again with another model, and remembers which models
 * it was asked to use.
 */
final class RecordingFallbackRunner implements ModelFallbackRunner
{
    /** @var list<int> the models the step ran again with, in order */
    public array $models = [];

    /** @var \Closure(int): NodeResult */
    private readonly \Closure $withModel;

    /** @var (\Closure(TaskNode): NodeResult)|null */
    private readonly ?\Closure $first;

    /**
     * @param callable(int): NodeResult             $withModel    what a run with another model returns
     * @param (callable(TaskNode): NodeResult)|null $first        what the first run returns; null when the test never starts one
     * @param list<Capability>                      $capabilities
     */
    public function __construct(
        callable $withModel,
        ?callable $first = null,
        private readonly array $capabilities = [Capability::DocumentGeneration],
    ) {
        $this->withModel = $withModel(...);
        $this->first = null === $first ? null : $first(...);
    }

    public function supportedCapabilities(): array
    {
        return $this->capabilities;
    }

    public function describe(): array
    {
        return [];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        if (null === $this->first) {
            throw new \LogicException('The first run belongs to the executor.');
        }

        return ($this->first)($node);
    }

    public function runWithModel(TaskNode $node, NodeContext $context, int $modelId): NodeResult
    {
        $this->models[] = $modelId;

        return ($this->withModel)($modelId);
    }
}
