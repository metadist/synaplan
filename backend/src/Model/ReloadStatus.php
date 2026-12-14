<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The state of one budget reload, as stored in BBILLING_RELOADS.BSTATUS.
 *
 * A reload starts as Pending. Only Paid adds credit. Pending, Failed and
 * ActionRequired keep the account's one open slot (BOPEN = 1), so no second
 * reload starts until the person or the payment settles the first. The rows
 * are written by {@see \App\Repository\BillingReloadRepository}.
 */
enum ReloadStatus: string
{
    /** What the API reports as the state of an account that has no open reload. It is not stored. */
    public const NO_RELOAD = 'none';

    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
    case ActionRequired = 'action_required';
    case Void = 'void';

    /** Whether a reload in this state still takes the account's open slot. */
    public function isOpen(): bool
    {
        return match ($this) {
            self::Pending, self::Failed, self::ActionRequired => true,
            self::Paid, self::Void => false,
        };
    }
}
