<?php

declare(strict_types=1);

namespace App\Service\Billing;

/**
 * How the stored text of a {@see BillingSetting} is read.
 *
 * BCONFIG and the environment both hold text. The kind says what the text
 * must be, so that {@see BillingSettings} can tell a readable value from a
 * typo and skip the typo.
 */
enum BillingSettingKind: string
{
    case Bool = 'boolean';
    case Int = 'whole number';
    case Float = 'number';
    case Text = 'text';
    case Json = 'JSON object or list';
}
