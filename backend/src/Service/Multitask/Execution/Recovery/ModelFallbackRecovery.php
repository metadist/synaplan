<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Recovery;

use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Execution\TurnStop;
use App\Service\Multitask\Plan\TaskNode;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * When the model of a step fails, run the step again with another model.
 *
 * A provider that stalls or answers with an error must not cost the person
 * the file they asked for. At most {@see FallbackModels::LIMIT} more models
 * are tried, and none is started once the fallbacks have used their time.
 * A failure another model cannot fix (no key, no quota, a file without
 * text) is not repeated.
 */
final readonly class ModelFallbackRecovery
{
    /** Seconds the fallbacks may take before no further model is started. */
    public const BUDGET_SECONDS = 180;

    public const META_FALLBACK = 'model_fallback';

    public function __construct(
        private FallbackModels $models,
        private LoggerInterface $logger,
        private ClockInterface $clock,
        private ?TurnStop $stop = null,
    ) {
    }

    /**
     * @param (callable(): void)|null $onRetry fired before each extra call
     */
    public function recover(TaskRunner $runner, TaskNode $node, NodeContext $context, NodeResult $result, ?callable $onRetry = null): NodeResult
    {
        $failure = self::failureOf($result);
        if (!$runner instanceof ModelFallbackRunner || null === $failure || !$failure['retryable']) {
            return $result;
        }

        $deadline = $this->now() + self::BUDGET_SECONDS;
        $attempts = 0;
        foreach ($this->models->after($context->userId, $failure['provider'], $failure['model_id'], $failure['features']) as $modelId) {
            if ($attempts > 0 && $this->now() > $deadline) {
                $this->logger->info('ModelFallbackRecovery: time used up, no further model', ['node' => $node->id]);
                break;
            }
            // No other model is started for a turn the person stopped.
            $this->stop?->check($context);
            ++$attempts;
            $this->logger->info('ModelFallbackRecovery: running the step again with another model', [
                'node' => $node->id,
                'capability' => $node->capability->value,
                'model_id' => $modelId,
                'attempt' => $attempts,
            ]);
            if (null !== $onRetry) {
                $onRetry();
            }

            $result = $runner->runWithModel($node, $context, $modelId);
            if ($result->isSuccessful()) {
                return new NodeResult(
                    $result->status,
                    $result->text,
                    $result->files,
                    array_merge($result->metadata, [self::META_FALLBACK => ['model_id' => $modelId, 'attempts' => $attempts]]),
                    $result->error,
                );
            }

            $failure = self::failureOf($result);
            if (null === $failure || !$failure['retryable']) {
                break;
            }
        }

        return $result;
    }

    /**
     * @return array{retryable: bool, provider: ?string, model_id: ?int, features: list<string>}|null null when the step did not fail on its model
     */
    private static function failureOf(NodeResult $result): ?array
    {
        $failure = $result->metadata[ModelFallbackRunner::META_FAILURE] ?? null;
        if ($result->isSuccessful() || !\is_array($failure)) {
            return null;
        }

        return [
            'retryable' => true === ($failure['retryable'] ?? false),
            'provider' => \is_string($failure['provider'] ?? null) && '' !== $failure['provider'] ? $failure['provider'] : null,
            'model_id' => \is_int($failure['model_id'] ?? null) && $failure['model_id'] > 0 ? $failure['model_id'] : null,
            'features' => self::featuresOf($failure['features'] ?? null),
        ];
    }

    /**
     * @return list<string>
     */
    private static function featuresOf(mixed $features): array
    {
        if (!\is_array($features)) {
            return [];
        }
        $out = [];
        foreach ($features as $feature) {
            if (\is_string($feature) && '' !== $feature) {
                $out[] = $feature;
            }
        }

        return $out;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
