<?php

declare(strict_types=1);

namespace App\Service\Iam\Policy;

/**
 * A call named no model, and the seat of the account does not reach the
 * model the provider would have answered with
 * ({@see \App\Service\Billing\SeatChatCall}).
 *
 * It happens when the installation has no usable model that the plan of
 * the seat reaches: the step found none, sent its call without one, and the
 * provider would have picked its own. Nobody chose that model, so the
 * sentence names none. It says what the person can know: the plan has no
 * model on this installation at the moment.
 *
 * It is a {@see ModelNotAllowedException} with the code of
 * {@see ModelNotInPlanException}, so a `catch` of the refusals of a plan
 * answers this one the same way.
 */
final class NoModelInPlanException extends ModelNotAllowedException
{
    /** The sentence a caller reads when the answer is not translated. */
    public const SENTENCE = 'No model of your plan is available on this installation right now.';

    /**
     * @param string $model the model the provider would have used, for the log and the diagnostics of an admin
     */
    public function __construct(string $model)
    {
        parent::__construct($model, self::SENTENCE);
    }

    public function errorCode(): string
    {
        return ModelNotInPlanException::CODE;
    }
}
