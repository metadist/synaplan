<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use Symfony\Component\HttpFoundation\Response;

/**
 * A reload the API must refuse, or could not carry out. The code is stable
 * and is what the app reacts to. The message is for a client that called
 * the endpoint directly.
 *
 * Thrown by {@see ReloadAdmission}, {@see ReloadCharger} and
 * {@see ReloadRecords}, and turned into the response by
 * {@see \App\Controller\ReloadController} and
 * {@see \App\Controller\ReloadRecordsController}.
 */
final class ReloadRefused extends \RuntimeException
{
    public const BILLING_OFF = 'STRIPE_NOT_CONFIGURED';
    public const PAYER_NOT_STRIPE = ReloadSettingsRejected::PAYER_NOT_STRIPE;
    public const PLAN_UNLIMITED = 'RELOAD_PLAN_UNLIMITED';
    public const AMOUNT_NOT_SET = ReloadSettingsRejected::AMOUNT_NOT_SET;
    public const AMOUNT_CHANGED = 'RELOAD_AMOUNT_CHANGED';
    public const ALREADY_OPEN = 'RELOAD_ALREADY_OPEN';
    public const NOTHING_OPEN = 'NO_OPEN_RELOAD';
    public const ENDED = 'RELOAD_ENDED';
    public const IN_PROGRESS = 'RELOAD_IN_PROGRESS';
    public const NO_INVOICE = 'RELOAD_INVOICE_NOT_FOUND';
    public const TAX_LOCATION_MISSING = 'RELOAD_TAX_LOCATION_MISSING';
    public const GATEWAY_UNAVAILABLE = 'RELOAD_GATEWAY_UNAVAILABLE';

    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus,
    ) {
        parent::__construct($message);
    }

    public static function billingOff(): self
    {
        return new self('Billing is not set up on this install.', self::BILLING_OFF, Response::HTTP_SERVICE_UNAVAILABLE);
    }

    public static function payerNotStripe(): self
    {
        return new self('An app store or a partner bills this account. Its budget cannot be reloaded here.', self::PAYER_NOT_STRIPE, Response::HTTP_CONFLICT);
    }

    public static function planUnlimited(): self
    {
        return new self('This plan has no usage limit, so there is nothing to reload.', self::PLAN_UNLIMITED, Response::HTTP_CONFLICT);
    }

    public static function amountNotSet(): self
    {
        return new self('This plan has no default reload amount, and the account has chosen none. There is nothing to reload.', self::AMOUNT_NOT_SET, Response::HTTP_CONFLICT);
    }

    public static function amountChanged(int $amountEur): self
    {
        return new self(sprintf('One reload is %d euros now. Confirm that amount.', $amountEur), self::AMOUNT_CHANGED, Response::HTTP_CONFLICT);
    }

    public static function amountOfTheOpenReload(int $amountEur): self
    {
        return new self(sprintf('The open reload is %d euros. Confirm that amount.', $amountEur), self::AMOUNT_CHANGED, Response::HTTP_CONFLICT);
    }

    public static function alreadyOpen(): self
    {
        return new self('A reload is already open. Finish or retry that one first.', self::ALREADY_OPEN, Response::HTTP_CONFLICT);
    }

    public static function nothingOpen(): self
    {
        return new self('There is no reload to ask about.', self::NOTHING_OPEN, Response::HTTP_CONFLICT);
    }

    public static function inProgress(): self
    {
        return new self('The payment of this reload is still being processed. It cannot be ended now; check it again in a moment.', self::IN_PROGRESS, Response::HTTP_CONFLICT);
    }

    public static function noInvoice(): self
    {
        return new self('This account has no such reload, or the reload has no invoice to show.', self::NO_INVOICE, Response::HTTP_NOT_FOUND);
    }

    public static function endedMeanwhile(): self
    {
        return new self('This reload was ended while it was being made. Nothing was charged.', self::ENDED, Response::HTTP_CONFLICT);
    }

    public static function taxLocationMissing(): self
    {
        return new self('The payment provider needs a billing address to work out the tax. Add one in the customer portal and reload again. Nothing was charged.', self::TAX_LOCATION_MISSING, Response::HTTP_CONFLICT);
    }

    public static function gatewayUnavailable(): self
    {
        return new self('The payment provider did not answer. Nothing was credited; try again in a moment.', self::GATEWAY_UNAVAILABLE, Response::HTTP_BAD_GATEWAY);
    }
}
