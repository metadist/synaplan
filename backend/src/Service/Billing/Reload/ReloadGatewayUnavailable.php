<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * A call to the payment provider did not do what it was asked to, for a
 * reason that is not the person's card. Thrown by a
 * {@see ReloadChargeGateway}.
 *
 * {@see $kind} says how much is known. Without an answer it is not known
 * whether the call was carried out, so {@see ReloadCharger} leaves a reload
 * open whose charge ended like that and repeats the same request later. An
 * error the provider answered with ends the request.
 */
final class ReloadGatewayUnavailable extends \RuntimeException
{
    /** The provider was not reached, or its answer was lost. */
    public const NO_ANSWER = 'no_answer';

    /**
     * The provider answered with an error. Stripe keeps that answer under
     * the idempotency key of the call and gives it again to every repeat.
     */
    public const REFUSED = 'refused';

    /**
     * @param self::* $kind
     */
    public function __construct(
        string $message,
        public readonly string $kind = self::NO_ANSWER,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
