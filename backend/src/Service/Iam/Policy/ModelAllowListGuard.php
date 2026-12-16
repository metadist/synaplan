<?php

declare(strict_types=1);

namespace App\Service\Iam\Policy;

use App\Entity\Model;
use App\Repository\ModelRepository;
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
 *
 * {@see assertInPlan()} and {@see assertIdInPlan()} are the seat rule
 * alone, for a place that stores or uses a model a request names and has
 * no other check to make.
 */
final readonly class ModelAllowListGuard
{
    public function __construct(
        private GroupPolicyService $policy,
        private ModelConfigService $modelConfig,
        private ?SeatModelPolicy $seatModels = null,
        private ?ModelRepository $models = null,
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
        $this->assertInPlan($userId, $model, $requested, $capability);
        if (!$this->isAllowed($userId, (int) $model->getId(), $capability)) {
            throw new ModelNotAllowedException($requested);
        }
    }

    /**
     * The seat rule alone. Does nothing while the rule does not act.
     *
     * @param string      $requested  the id the caller sent, quoted back in the error
     * @param string|null $capability what the model is asked for, e.g. `CHAT`
     *
     * @throws ModelNotInPlanException when the seat of the account does not reach the model
     */
    public function assertInPlan(int $userId, Model $model, string $requested, ?string $capability = null): void
    {
        if (null !== $this->seatModels && !$this->seatModels->allowsAccount($userId, $model, $capability)) {
            throw new ModelNotInPlanException($requested, $this->seatModels->availableOn($model, $capability));
        }
    }

    /**
     * {@see assertInPlan()} for the id of a row, as a save names it. The
     * row is looked up only when the rule limits the account, and the
     * refusal quotes the name of the model. An id that names no row passes:
     * whether the model exists is the question of the caller.
     *
     * @throws ModelNotInPlanException when the seat of the account does not reach the model
     */
    public function assertIdInPlan(int $userId, int $modelId, ?string $capability = null): void
    {
        if ($modelId <= 0 || null === $this->seatModels?->limitedSeatOf($userId)) {
            return;
        }
        $model = $this->models?->find($modelId);
        if ($model instanceof Model) {
            $this->assertInPlan($userId, $model, $model->getProviderId() ?: $model->getName(), $capability);
        }
    }

    /**
     * Whether the seat rule limits this account to the models of a plan. A list
     * that names models by another id asks this first, so an account
     * without a limit costs no lookup per entry.
     */
    public function limitsAccount(int $userId): bool
    {
        return null !== $this->seatModels?->limitedSeatOf($userId);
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
