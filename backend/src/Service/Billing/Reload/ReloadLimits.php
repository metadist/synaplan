<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Service\Billing\BillingSetting;
use App\Service\Billing\BillingSettings;
use Psr\Log\LoggerInterface;

/**
 * The operator's reload switches, as the reload code may use them.
 *
 * Every value comes through {@see BillingSettings}, so the environment pin
 * (`CONFIG_BILLING_RELOAD_…`) wins over the stored BCONFIG row and that over
 * the default. This class adds the rules a value has to meet beyond its
 * kind. A value that breaks one is logged and the default in code applies,
 * so a typo in a values file never raises a charge or lifts a limit.
 *
 * Read by {@see ReloadSettings} and {@see ReloadSettingsChange} for a
 * person's amount, and by {@see ReloadOverview} for the reload API.
 */
final readonly class ReloadLimits
{
    /** The reload amount in euros of a level the default map does not name. */
    public const OTHER_LEVELS_EUR = 10;

    public const TAX_EXCLUSIVE = 'exclusive';
    public const TAX_INCLUSIVE = 'inclusive';

    public function __construct(
        private BillingSettings $settings,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Whether the installation may start a reload by itself. Read on every
     * call, so switching it off holds from the next request on.
     */
    public function autoReloadOn(): bool
    {
        return $this->settings->bool(BillingSetting::AUTO_RELOAD);
    }

    /** The remaining budget in euros at or under which an automatic reload starts. */
    public function triggerEur(): float
    {
        $value = $this->settings->float(BillingSetting::RELOAD_TRIGGER_EUR);
        if ($value >= 0.0) {
            return $value;
        }
        $this->ignored(BillingSetting::RELOAD_TRIGGER_EUR, 'is below zero');

        return (float) BillingSetting::RELOAD_TRIGGER_EUR->default();
    }

    /** How many automatic reloads one account may start in one billing month. Zero means none. */
    public function maxPerPeriod(): int
    {
        $value = $this->settings->int(BillingSetting::RELOAD_MAX_PER_PERIOD);
        if ($value >= 0) {
            return $value;
        }
        $this->ignored(BillingSetting::RELOAD_MAX_PER_PERIOD, 'is below zero');

        return (int) BillingSetting::RELOAD_MAX_PER_PERIOD->default();
    }

    /**
     * The smallest and the largest reload a person can choose, in whole
     * euros. A bound under one euro counts as not set. A minimum above the
     * maximum counts as not set for both.
     *
     * @return array{0: int, 1: int}
     */
    public function range(): array
    {
        $min = $this->bound(BillingSetting::RELOAD_MIN_EUR);
        $max = $this->bound(BillingSetting::RELOAD_MAX_EUR);
        if ($min <= $max) {
            return [$min, $max];
        }
        $this->ignored(BillingSetting::RELOAD_MIN_EUR, 'is above '.BillingSetting::RELOAD_MAX_EUR->value);
        $this->ignored(BillingSetting::RELOAD_MAX_EUR, 'is below '.BillingSetting::RELOAD_MIN_EUR->value);

        return [(int) BillingSetting::RELOAD_MIN_EUR->default(), (int) BillingSetting::RELOAD_MAX_EUR->default()];
    }

    /**
     * The reload amount in whole euros that applies to a person on $level
     * whose stored choice is $chosen. That is the choice when it is a whole
     * number inside {@see range()}. Otherwise it is the default of the
     * level, moved into the range, so that every amount this returns is one
     * the API would accept too.
     */
    public function amountFor(string $level, mixed $chosen): int
    {
        [$min, $max] = $this->range();
        if (is_int($chosen) && $chosen >= $min && $chosen <= $max) {
            return $chosen;
        }

        $map = $this->defaultMap($this->settings->json(BillingSetting::RELOAD_DEFAULT_EUR));
        if (null === $map) {
            $this->ignored(BillingSetting::RELOAD_DEFAULT_EUR, 'is not an object of level codes and whole euros');
            $map = $this->defaultMap((array) json_decode(BillingSetting::RELOAD_DEFAULT_EUR->default(), true)) ?? [];
        }

        return max($min, min($max, $map[strtoupper($level)] ?? self::OTHER_LEVELS_EUR));
    }

    /** The reload amount in whole euros of a person on $level who chose none. */
    public function defaultEurFor(string $level): int
    {
        return $this->amountFor($level, null);
    }

    /** `exclusive` when tax comes on top of a reload, `inclusive` when it is part of it. */
    public function taxBehavior(): string
    {
        $value = strtolower(trim($this->settings->string(BillingSetting::RELOAD_TAX_BEHAVIOR)));
        if (in_array($value, [self::TAX_EXCLUSIVE, self::TAX_INCLUSIVE], true)) {
            return $value;
        }
        $this->ignored(BillingSetting::RELOAD_TAX_BEHAVIOR, 'is neither exclusive nor inclusive');

        return BillingSetting::RELOAD_TAX_BEHAVIOR->default();
    }

    /** One bound of the range: the setting, or its default when it is under one euro. */
    private function bound(BillingSetting $setting): int
    {
        $value = $this->settings->int($setting);
        if ($value >= 1) {
            return $value;
        }
        $this->ignored($setting, 'is under one euro');

        return (int) $setting->default();
    }

    /**
     * The decoded default map with upper-case level codes, or null when it
     * is a list or holds anything but whole euros of at least one.
     *
     * @param array<array-key, mixed> $decoded
     *
     * @return array<string, int>|null
     */
    private function defaultMap(array $decoded): ?array
    {
        $map = [];
        // Every entry has to be a level code with a whole, positive amount.
        foreach ($decoded as $level => $euros) {
            $whole = is_int($euros) || is_float($euros) || is_string($euros) ? filter_var($euros, \FILTER_VALIDATE_INT) : false;
            if (!is_string($level) || false === $whole || $whole < 1) {
                return null;
            }
            $map[strtoupper($level)] = $whole;
        }

        return $map;
    }

    /** Logs that a readable value was not used. The value itself stays out of the log. */
    private function ignored(BillingSetting $setting, string $why): void
    {
        $this->logger->warning('Billing setting {setting} {why} and is ignored; the default applies.', [
            'setting' => $setting->value,
            'why' => $why,
        ]);
    }
}
