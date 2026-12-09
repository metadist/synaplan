<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Recovery;

use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Plan\TaskNode;

/**
 * A runner whose step is a model call that another model can make as well.
 * When the model fails, {@see ModelFallbackRecovery} runs the step again
 * with the next model.
 */
interface ModelFallbackRunner extends TaskRunner
{
    /**
     * Metadata key a failed result uses to say what went wrong with the
     * model: `['retryable' => bool, 'provider' => ?string, 'model_id' => ?int, 'features' => list<string>]`.
     * `retryable` is true when another model could do better. `features`
     * names what that model must be able to do.
     */
    public const META_FAILURE = 'model_failure';

    /**
     * The same step, made by the given model. A failure after this call
     * says that other models were tried too.
     */
    public function runWithModel(TaskNode $node, NodeContext $context, int $modelId): NodeResult;
}
