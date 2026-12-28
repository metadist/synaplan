<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * A change of the reload settings the API must refuse. The code is stable
 * and is what the app reacts to. The message is for a client that called
 * the endpoint directly.
 *
 * Thrown by {@see ReloadSettingsChange::apply()} and turned into the
 * response by {@see \App\Controller\ReloadController::save()}.
 */
final class ReloadSettingsRejected extends \RuntimeException
{
    public const AMOUNT_TOO_LOW = 'RELOAD_AMOUNT_TOO_LOW';
    public const AMOUNT_INVALID = 'RELOAD_AMOUNT_INVALID';
    public const PAYER_NOT_STRIPE = 'PAYER_NOT_STRIPE';
    public const NEEDS_SAVED_CARD = 'RELOAD_NEEDS_SAVED_CARD';
    public const AMOUNT_NOT_SET = 'RELOAD_AMOUNT_NOT_SET';
    public const PER_PERIOD_INVALID = 'RELOAD_MAX_PER_PERIOD_INVALID';
    public const TRIGGER_INVALID = 'RELOAD_TRIGGER_INVALID';

    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus,
    ) {
        parent::__construct($message);
    }
}
