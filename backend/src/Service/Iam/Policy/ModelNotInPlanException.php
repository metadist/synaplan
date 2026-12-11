<?php

declare(strict_types=1);

namespace App\Service\Iam\Policy;

/**
 * A request named a model that the caller's seat does not reach
 * ({@see \App\Service\Billing\SeatModelPolicy}).
 *
 * It is a {@see ModelNotAllowedException}, so every route that answers 403
 * for the allow-list answers 403 for the plan too. The `code` differs
 * ({@see CODE}), and the sentence names the plan that has the model.
 *
 * The words "not included in your plan" are fixed. The desktop app reads
 * them to tell a refused model from any other 403.
 */
final class ModelNotInPlanException extends ModelNotAllowedException
{
    public const CODE = 'model_not_in_plan';

    /**
     * Writes the sentence the caller reads: the model is not in the plan, and
     * the plan that has it, when one is for sale.
     *
     * @param string|null $availableOn the name of the lowest plan on sale that reaches the model, null when none does
     */
    public function __construct(string $model, public readonly ?string $availableOn = null)
    {
        $sentence = sprintf('The model `%s` is not included in your plan.', $model);
        if (null !== $availableOn && '' !== $availableOn) {
            $sentence .= sprintf(' It is available on %s.', $availableOn);
        }

        parent::__construct($model, $sentence);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
