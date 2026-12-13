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
 * {@see PayFirst\PayFirstConfig}. The reload settings are read by
 * {@see Reload\ReloadLimits}, which also decides what a readable value has
 * to be to count (a minimum that is not above the maximum, a known tax
 * behavior).
 */
enum BillingSetting: string
{
    public const GROUP = 'BILLING';

    /** Percent added to the provider cost when a usage budget is read. */
    case MARKUP_PERCENT = 'MARKUP_PERCENT';

    /** Whether a person without an account can pay first and get the account afterwards. */
    case PAY_FIRST = 'PAY_FIRST';

    /** Whether the installation may start a reload by itself. Off stops every new automatic charge. */
    case AUTO_RELOAD = 'AUTO_RELOAD';

    /** The remaining budget in euros at or under which an automatic reload starts. */
    case RELOAD_TRIGGER_EUR = 'RELOAD_TRIGGER_EUR';

    /** How many automatic reloads one account may start in one billing month. */
    case RELOAD_MAX_PER_PERIOD = 'RELOAD_MAX_PER_PERIOD';

    /** The smallest reload a person can choose, in whole euros. */
    case RELOAD_MIN_EUR = 'RELOAD_MIN_EUR';

    /** The largest reload a person can choose, in whole euros. */
    case RELOAD_MAX_EUR = 'RELOAD_MAX_EUR';

    /** The reload amount of a person who chose none: a JSON object, level code to whole euros. */
    case RELOAD_DEFAULT_EUR = 'RELOAD_DEFAULT_EUR';

    /** Whether tax comes on top of a reload (`exclusive`) or is part of it (`inclusive`). */
    case RELOAD_TAX_BEHAVIOR = 'RELOAD_TAX_BEHAVIOR';

    /** What the stored text must be to count as a value. */
    public function kind(): BillingSettingKind
    {
        return match ($this) {
            self::MARKUP_PERCENT, self::RELOAD_TRIGGER_EUR => BillingSettingKind::Float,
            self::PAY_FIRST, self::AUTO_RELOAD => BillingSettingKind::Bool,
            self::RELOAD_MAX_PER_PERIOD, self::RELOAD_MIN_EUR, self::RELOAD_MAX_EUR => BillingSettingKind::Int,
            self::RELOAD_DEFAULT_EUR => BillingSettingKind::Json,
            self::RELOAD_TAX_BEHAVIOR => BillingSettingKind::Text,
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
            self::MARKUP_PERCENT => '2.5',
            self::PAY_FIRST => 'false',
            self::AUTO_RELOAD => 'false',
            self::RELOAD_TRIGGER_EUR => '1.00',
            self::RELOAD_MAX_PER_PERIOD => '3',
            self::RELOAD_MIN_EUR => '10',
            self::RELOAD_MAX_EUR => '500',
            // A level that is not named here has no default: its accounts reload only an amount they chose.
            self::RELOAD_DEFAULT_EUR => '{"EDU":10,"CORE":30,"PRO":50}',
            self::RELOAD_TAX_BEHAVIOR => 'exclusive',
        };
    }

    /** The variable that pins this setting: `MARKUP_PERCENT` → `CONFIG_BILLING_MARKUP_PERCENT`. */
    public function envVar(): string
    {
        return ConfigEnvOverride::envVarFor(self::GROUP, $this->value);
    }
}
