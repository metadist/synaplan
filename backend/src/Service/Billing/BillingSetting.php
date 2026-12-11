<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Model\ConfigEnvOverride;

/**
 * Every billing setting an operator decides, stored in BCONFIG group `BILLING`.
 *
 * One list, so that every setting on it can be set from the environment
 * (`CONFIG_BILLING_<CASE>`, {@see ConfigEnvOverride}) and is named in
 * `docs/CONFIGURATION.md`, "Seats and billing". Partners install with the Helm
 * chart and configure the instance from env files only. A billing setting
 * that is not on this list cannot be set there, so it must not exist.
 *
 * The case value is the BCONFIG setting name. {@see BillingSettings} reads the
 * values. Two readers are older than this list and read their setting
 * themselves: `RateLimitService::getMarkupPercent()` and
 * {@see PayFirst\PayFirstConfig}.
 */
enum BillingSetting: string
{
    public const GROUP = 'BILLING';

    /** Percent added to the provider cost when a usage budget is read. */
    case MARKUP_PERCENT = 'MARKUP_PERCENT';

    /** Whether a person without an account can pay first and get the account afterwards. */
    case PAY_FIRST = 'PAY_FIRST';

    /** What the stored text must be to count as a value. */
    public function kind(): BillingSettingKind
    {
        return match ($this) {
            self::MARKUP_PERCENT => BillingSettingKind::Float,
            self::PAY_FIRST => BillingSettingKind::Bool,
        };
    }

    /**
     * The value used when neither the environment nor BCONFIG holds a
     * readable one. Written as stored text, so it is read like any other
     * value.
     */
    public function default(): string
    {
        return match ($this) {
            // Must equal RateLimitService::DEFAULT_MARKUP_PERCENT; MarkupFromEnvTest keeps the two together.
            self::MARKUP_PERCENT => '10',
            self::PAY_FIRST => 'false',
        };
    }

    /** The variable that pins this setting: `MARKUP_PERCENT` → `CONFIG_BILLING_MARKUP_PERCENT`. */
    public function envVar(): string
    {
        return ConfigEnvOverride::envVarFor(self::GROUP, $this->value);
    }
}
