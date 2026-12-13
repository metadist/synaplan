<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\AI\Exception\ModelNotConfiguredException;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\ModelConfigService;

/**
 * The model a step of the widget owner runs on: the setup interview and the
 * summary of the widget's chats.
 *
 * Such a step may carry a model id of its own, stored with its prompt. This
 * class is the one place that takes that id. It refuses a model the seat of
 * the account does not reach when the prompt is saved ({@see storable()}),
 * and it passes over a stored id the seat does not reach when the step runs
 * ({@see resolve()}, {@see reaches()}), so an id that was stored before the
 * account changed its plan is not used: the step runs on the model the
 * account would get without one.
 *
 * Only the seat rule is asked. While it does not act, every method answers
 * what the two widget services answered before this class existed.
 */
final readonly class WidgetStepModel
{
    private const CAPABILITY = 'CHAT';

    public function __construct(
        private ModelConfigService $models,
        private ?GroupPolicyService $policy = null,
        private ?ModelAllowListGuard $guard = null,
    ) {
    }

    /**
     * The provider and the model a step runs on. The first candidate that
     * names a usable model wins: the id stored with the prompt of the
     * step, the analysis default of the owner, the chat default of the
     * owner, the chat default of the installation. A candidate the seat
     * of the owner does not reach is passed over, the last one included.
     *
     * @param string $step the name of the step in the error, e.g. `widget setup`
     *
     * @return array{provider: string, model: string, model_id: int}
     *
     * @throws ModelNotConfiguredException when no candidate names a usable model
     */
    public function resolve(int $ownerId, ?int $storedModelId, string $step): array
    {
        $candidates = array_filter([
            $storedModelId,
            // Text Analytics (ANALYZE → CHAT), never a hardcoded model id.
            $this->models->getSummaryModelConfig($ownerId)['model_id'],
            $this->models->getDefaultModel(self::CAPABILITY, $ownerId),
            $this->models->getDefaultModel(self::CAPABILITY, 0),
        ]);

        foreach ($candidates as $modelId) {
            if ($modelId <= 0 || !$this->reaches($ownerId, $modelId)) {
                continue;
            }

            $provider = $this->models->getProviderForModel($modelId);
            $modelName = $this->models->getModelName($modelId);

            if ($provider && $modelName) {
                return ['provider' => $provider, 'model' => $modelName, 'model_id' => $modelId];
            }
        }

        throw new ModelNotConfiguredException(sprintf('No AI model configured for %s. Please configure a default CHAT model in settings.', $step));
    }

    /** The analysis default of the owner, which a step uses when its prompt stores no model. 0 when none is configured. */
    public function analysisDefault(int $ownerId): int
    {
        return $this->models->getSummaryModelConfig($ownerId)['model_id'] ?? 0;
    }

    /** The chat default of an account, or null when it has none. */
    public function chatDefault(?int $userId): ?int
    {
        return $this->models->getDefaultModel(self::CAPABILITY, $userId);
    }

    /** Whether the seat of the owner reaches a model id stored with a step. True while the seat rule does not act. */
    public function reaches(int $ownerId, int $modelId): bool
    {
        return null === $this->policy || $this->policy->seatReaches($ownerId, $modelId, self::CAPABILITY);
    }

    /**
     * The model id to store with the prompt of a step: the id the request
     * names, or -1 when it names none.
     *
     * @param mixed $named the `modelId` of the request body
     *
     * @throws ModelNotInPlanException when the seat of the account does not reach the named model
     */
    public function storable(int $userId, mixed $named): int
    {
        $modelId = isset($named) ? (int) $named : -1;
        $this->guard?->assertIdInPlan($userId, $modelId, self::CAPABILITY);

        return $modelId;
    }
}
