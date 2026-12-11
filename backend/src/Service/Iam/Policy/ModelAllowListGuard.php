<?php

declare(strict_types=1);

namespace App\Service\Iam\Policy;

use App\Entity\Model;
use App\Service\Billing\SeatModelPolicy;
use App\Service\ModelConfigService;

/**
 * Checks a model the caller named in an API request: first against the
 * seat of the account ({@see SeatModelPolicy}), then against the group
 * allow-list (`MODELS.ALLOWED`).
 *
 * Only named models are checked. A default comes from ModelConfigService,
 * which already applies both rules. An admin can lock a default outside
 * the allow-list, and naming that locked default is accepted as well: the
 * same model must not run when the request omits it and answer 403 when
 * the request names it. A lock does not reach past the seat.
 */
final readonly class ModelAllowListGuard
{
    public function __construct(
        private GroupPolicyService $policy,
        private ModelConfigService $modelConfig,
        private ?SeatModelPolicy $seatModels = null,
    ) {
    }

    /**
     * The seat is asked first, so a caller whose plan does not hold the
     * model reads that, and which plan does, whatever the allow-list says.
     *
     * @param string      $requested  the id the caller sent, quoted back in the error
     * @param string|null $capability DEFAULTMODEL capability (e.g. `CHAT`) whose configured default is also accepted
     *
     * @throws ModelNotInPlanException  when the seat of the account does not reach the model
     * @throws ModelNotAllowedException when the group allow-list does not hold it
     */
    public function assertAllowed(int $userId, Model $model, string $requested, ?string $capability = null): void
    {
        if (null !== $this->seatModels && !$this->seatModels->allowsAccount($userId, $model)) {
            throw new ModelNotInPlanException($requested, $this->seatModels->availableOn($model));
        }
        if (!$this->isAllowed($userId, (int) $model->getId(), $capability)) {
            throw new ModelNotAllowedException($requested);
        }
    }

    public function isAllowed(int $userId, int $modelId, ?string $capability = null): bool
    {
        if ($this->policy->isModelAllowed($userId, $modelId)) {
            return true;
        }

        return null !== $capability && $modelId === $this->modelConfig->getConfiguredDefaultModel($capability, $userId);
    }

    /**
     * The models the allow-list accepts, in their given order. Resolves the
     * allow-list once instead of once per model.
     *
     * @param list<Model> $models
     *
     * @return list<Model>
     */
    public function filterAllowed(int $userId, array $models): array
    {
        $rows = array_map(static fn (Model $model): array => [
            'id' => (int) $model->getId(),
            'service' => $model->getService(),
            'providerId' => $model->getProviderId(),
            'tag' => $model->getTag(),
        ], $models);
        $allowed = array_flip(array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->policy->filterModelsByAllowList($userId, $rows),
        ));

        return array_values(array_filter($models, static fn (Model $model): bool => isset($allowed[(int) $model->getId()])));
    }
}
