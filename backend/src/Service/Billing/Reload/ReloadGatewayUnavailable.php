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
 * error the provider answered with ends the request. Some of those errors
 * have a kind of their own, because the reload reacts to them.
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
     * The provider answered that it knows no such invoice. It was deleted
     * as a draft, or it never existed there. Nobody can pay it.
     */
    public const NO_SUCH_INVOICE = 'no_such_invoice';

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
