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
 * behavior). The settings of the models a seat reaches are read by
 * {@see SeatModelRules}, which does the same for them, and the fees on a
 * service's price by {@see ProviderFee}.
 */
enum BillingSetting: string
{
    public const GROUP = 'BILLING';

    /**
     * The plans the models of the frontier services started on when the
     * plan of a model replaced its price class (December 2026): what each
     * seat reached then. A later version at the same price joins the plan of
     * the version before it. A model that is not named is for PRO only.
     */
    private const STARTING_PLAN_MODELS = [
        'anthropic:claude-haiku-4-5-20251001' => 'CORE',
        'anthropic:claude-haiku-5-5' => 'EDU',
        'anthropic:claude-sonnet-5' => 'CORE',
        'anthropic:claude-sonnet-5-5' => 'CORE',
        'anthropic:claude-sonnet-5-6' => 'CORE',
        'google:gemini-2.5-flash' => 'CORE',
        'google:gemini-2.5-flash-lite' => 'EDU',
        'google:gemini-2.5-pro' => 'CORE',
        'google:gemini-3-flash-preview' => 'CORE',
        'google:gemini-3.1-flash-lite' => 'CORE',
        'google:gemini-3.1-pro-preview' => 'CORE',
        'google:gemini-3.5-flash' => 'CORE',
        'google:gemini-3.5-flash-lite' => 'CORE',
        'google:gemini-3.6-flash' => 'CORE',
        'google:gemini-3.7-flash' => 'CORE',
        'google:gemini-3.8-flash' => 'EDU',
        'google:gemini-4-hydrogen' => 'CORE',
        'google:gemini-4-neon' => 'CORE',
        'meta:muse-spark-1.3' => 'CORE',
        'openai:gpt-6-luna' => 'EDU',
        'openai:gpt-6-sol' => 'CORE',
        'openai:gpt-6.1-sol' => 'CORE',
        'openai:gpt-6.1-terra' => 'CORE',
        'openai:gpt-6.2-sol' => 'CORE',
        'xai:grok-4.5' => 'CORE',
        'xai:grok-4.6' => 'CORE',
        'xai:grok-4.7' => 'CORE',
    ];

    /** Percent added to the provider cost when a usage budget is read. */
    case MARKUP_PERCENT = 'MARKUP_PERCENT';

    /** What the installation pays on top of a service's price, such as a card fee: a JSON object, catalog service name to percent. */
    case PROVIDER_FEE_PERCENT = 'PROVIDER_FEE_PERCENT';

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

    /** Whether a seat reaches only the models of its plan. Off lifts every model rule. Acts only with Stripe billing. */
    case SEAT_MODEL_RULES = 'SEAT_MODEL_RULES';

    /** The services whose models a plan reaches only when they are assigned to it: catalog service names, comma-separated. */
    case FRONTIER_SERVICES = 'FRONTIER_SERVICES';

    /** The lowest plan of each model of a frontier service: a JSON object, catalog key to `EDU`, `CORE`, `PRO` or `NONE`. */
    case PLAN_MODELS = 'PLAN_MODELS';

    /** The chat model a level starts on: a JSON object, level code to catalog key. */
    case SEAT_DEFAULT_CHAT = 'SEAT_DEFAULT_CHAT';

    /** What the stored text must be to count as a value. */
    public function kind(): BillingSettingKind
    {
        return match ($this) {
            self::MARKUP_PERCENT, self::RELOAD_TRIGGER_EUR => BillingSettingKind::Float,
            self::PAY_FIRST, self::AUTO_RELOAD, self::SEAT_MODEL_RULES => BillingSettingKind::Bool,
            self::RELOAD_MAX_PER_PERIOD, self::RELOAD_MIN_EUR, self::RELOAD_MAX_EUR => BillingSettingKind::Int,
            self::PROVIDER_FEE_PERCENT, self::RELOAD_DEFAULT_EUR, self::PLAN_MODELS, self::SEAT_DEFAULT_CHAT => BillingSettingKind::Json,
            self::RELOAD_TAX_BEHAVIOR, self::FRONTIER_SERVICES => BillingSettingKind::Text,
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
            // A service that is not named here has no fee.
            self::PROVIDER_FEE_PERCENT => '{}',
            self::PAY_FIRST => 'false',
            self::AUTO_RELOAD => 'false',
            self::RELOAD_TRIGGER_EUR => '1.00',
            self::RELOAD_MAX_PER_PERIOD => '3',
            self::RELOAD_MIN_EUR => '10',
            self::RELOAD_MAX_EUR => '500',
            // A level that is not named here has no default: its accounts reload only an amount they chose.
            self::RELOAD_DEFAULT_EUR => '{"EDU":10,"CORE":30,"PRO":50}',
            self::RELOAD_TAX_BEHAVIOR => 'exclusive',
            self::SEAT_MODEL_RULES => 'false',
            self::FRONTIER_SERVICES => 'openai,anthropic,google,meta,xai',
            // A model of a frontier service that is not named here is for PRO only.
            self::PLAN_MODELS => (string) json_encode(self::STARTING_PLAN_MODELS, \JSON_UNESCAPED_SLASHES),
            // A level that is not named here starts on the default of the installation.
            self::SEAT_DEFAULT_CHAT => '{"EDU":"groq:openai/gpt-oss-120b:chat"}',
        };
    }

    /** The variable that pins this setting: `MARKUP_PERCENT` → `CONFIG_BILLING_MARKUP_PERCENT`. */
    public function envVar(): string
    {
        return ConfigEnvOverride::envVarFor(self::GROUP, $this->value);
    }
}
