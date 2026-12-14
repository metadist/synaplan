<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Who started a budget reload, as stored in BBILLING_RELOADS.BTRIGGER.
 *
 * Only Auto counts against the limit of automatic reloads in a billing
 * month ({@see \App\Repository\BillingReloadRepository::countAutomaticInPeriod()}).
 */
enum ReloadTrigger: string
{
    /** The system, because the budget ran low and the person agreed to it. */
    case Auto = 'auto';

    /** The person, with a click. */
    case Manual = 'manual';
}
