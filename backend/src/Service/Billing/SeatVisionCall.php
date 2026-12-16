<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\ModelNotInPlanException;

/**
 * Whether the seat of an account reaches the model a provider is about to
 * read a picture with.
 *
 * Picture analysis walks a list of providers. When the model of the
 * account cannot answer, the next provider is called with the model it
 * picks by itself, and that model was never asked about. This class is
 * asked for each provider before the call, with the model the call would
 * use. The model is known by its catalog row. One model can have two
 * rows, a vision row and a chat row. Reading a picture is what the vision
 * row is for, so the vision row decides; the chat row stands in only for a
 * model that has no vision row. Both rows of a model have the same plan.
 * A model without a row has the plan the setting names for it, and a
 * model of a frontier service that it does not name is for PRO only.
 *
 * It answers "reached" for every account while the seat rule does not act,
 * and for every account whose level the rule does not limit, without a
 * lookup.
 */
final readonly class SeatVisionCall
{
    private const CAPABILITY = 'PIC2TEXT';

    /** The tags of a row that reads a picture. The order is the rule: the vision row, and the chat row only without one. */
    private const TAGS = ['pic2text', 'chat'];

    public function __construct(
        private SeatModelPolicy $policy,
        private ModelRepository $models,
    ) {
    }

    /**
     * The refusal for a model the seat of the account does not reach, or
     * null when the call may go ahead.
     *
     * @param string $provider the name the provider reports, in any case
     * @param string $model    the model id the call would send to the provider
     */
    public function refusal(?int $userId, string $provider, string $model): ?ModelNotInPlanException
    {
        if (null === $this->policy->limitedSeatOf($userId)) {
            return null;
        }
        $row = $this->rowOf($provider, $model);
        if (null === $row) {
            return $this->policy->allowsUnlisted($userId, $provider, $model) ? null : new ModelNotInPlanException($model);
        }

        return $this->policy->allowsAccount($userId, $row, self::CAPABILITY)
            ? null
            : new ModelNotInPlanException($model, $this->policy->availableOn($row, self::CAPABILITY));
    }

    /** The catalog row that decides the plan of a provider's model: its vision row, else its chat row, else null. */
    private function rowOf(string $provider, string $model): ?Model
    {
        foreach (self::TAGS as $tag) {
            $id = $this->models->findIdByServiceProviderIdAndTag($provider, $model, $tag);
            $row = null === $id ? null : $this->models->find($id);
            if ($row instanceof Model) {
                return $row;
            }
        }

        return null;
    }
}
