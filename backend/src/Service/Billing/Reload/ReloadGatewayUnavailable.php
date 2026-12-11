<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * The payment provider could not be reached, or refused a call for a
 * reason that is not the person's card. Thrown by a
 * {@see ReloadChargeGateway}. Whether money moved is not known when this is
 * thrown from a charge, so {@see ReloadCharger} leaves such a reload open.
 */
final class ReloadGatewayUnavailable extends \RuntimeException
{
}
