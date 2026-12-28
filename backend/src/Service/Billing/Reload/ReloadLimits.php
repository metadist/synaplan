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
 * kind. A value that breaks one is logged and the default in code applies.
 * So a limit that cannot be read, is under one euro, or contradicts the
 * other limit gives the default range of 10 to 200 euros, and a cap that
 * cannot be read or is below zero gives the default cap of 5. A broken upper
 * limit therefore means the default, which can be higher than what the
 * operator meant.
 *
 * The switch for automatic reloads is the one that fails closed
 * ({@see autoReloadOn()}).
 *
 * Read by {@see ReloadSettings} and {@see ReloadSettingsChange} for a
 * person's amount, and by {@see ReloadOverview} for the reload API.
 */
final readonly class ReloadLimits
{
    public const TAX_EXCLUSIVE = 'exclusive';
    public const TAX_INCLUSIVE = 'inclusive';

    public function __construct(
        private BillingSettings $settings,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Whether the installation may start a reload by itself. This is the
     * switch that stops charges, so it fails closed: a pin that is set and
     * is no boolean reads as off, whatever is stored.
     *
     * Nothing is remembered here, and the stored row is read from the
     * database at every question, so switching it off holds from the next
     * question on, also in a worker that runs for hours. The code that
     * charges reads this at the moment of the charge, once per message.
     */
    public function autoReloadOn(): bool
    {
        return $this->settings->boolOffWhenPinIsUnreadable(BillingSetting::AUTO_RELOAD);
    }

    /** The remaining budget in euros at or under which an automatic reload starts for a person who chose none. */
    public function triggerEur(): float
    {
        $value = $this->settings->float(BillingSetting::RELOAD_TRIGGER_EUR);
        if ($value >= 0.0) {
            return $value;
        }
        $this->ignored(BillingSetting::RELOAD_TRIGGER_EUR, 'is below zero');

        return (float) BillingSetting::RELOAD_TRIGGER_EUR->default();
    }

    /**
     * The most automatic reloads one account may start in one billing
     * month, whatever its person chose. Zero means none.
     */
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
     * How many automatic reloads one billing month allows a person whose
     * stored choice is $chosen. A person who chose a number of at least one
     * keeps it, and it never reads above the operator's number
     * ({@see maxPerPeriod()}). A person who chose none gets the operator's
     * number.
     */
    public function perPeriodFor(mixed $chosen): int
    {
        $most = $this->maxPerPeriod();

        return is_int($chosen) && $chosen >= 1 ? min($chosen, $most) : $most;
    }

    /**
     * The remaining budget in euros at or under which an automatic reload
     * starts for a person whose stored choice is $chosen and whose reload
     * amount is $amountEur. A stored number is the person's: the whole
     * euros they picked, or the line they were shown when they switched the
     * automatic reload on. Without one the operator's value applies
     * ({@see triggerEur()}). Either always reads under the amount: a reload
     * has to lift the budget over the line that started it, or the next one
     * follows at once.
     */
    public function triggerFor(mixed $chosen, ?int $amountEur): float
    {
        $line = (is_int($chosen) || is_float($chosen)) && $chosen >= 0 ? (float) $chosen : $this->triggerEur();

        return null === $amountEur ? $line : min($line, (float) max(0, $amountEur - 1));
    }

    /**
     * Whether this install starts any reload without a click: the
     * operator's switch is on, and a billing month allows at least one.
     */
    public function startsAutomaticReloads(): bool
    {
        return $this->autoReloadOn() && $this->maxPerPeriod() >= 1;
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
     * whose stored choice is $chosen. A person who chose an amount keeps it:
     * above the maximum it reads as the maximum, below the minimum as the
     * minimum, and never as the default of the level. A person who chose
     * none gets that default, moved into the range. So every amount this
     * returns is one the API would accept too.
     *
     * Null when the person chose none and the default map does not name
     * their level. Such an account has nothing to reload until it chooses
     * an amount: the seats have a default reload, the other levels reload
     * only when the person asked for it.
     */
    public function amountFor(string $level, mixed $chosen): ?int
    {
        [$min, $max] = $this->range();
        if (is_int($chosen)) {
            return max($min, min($max, $chosen));
        }

        $map = $this->defaultMap($this->settings->json(BillingSetting::RELOAD_DEFAULT_EUR));
        if (null === $map) {
            $this->ignored(BillingSetting::RELOAD_DEFAULT_EUR, 'is not an object of level codes and whole euros');
            $map = $this->defaultMap((array) json_decode(BillingSetting::RELOAD_DEFAULT_EUR->default(), true)) ?? [];
        }

        $default = $map[strtoupper($level)] ?? null;

        return null === $default ? null : max($min, min($max, $default));
    }

    /**
     * Whether a reload without a click may charge what the person chose.
     * It may not while they chose nothing, and not while their amount is
     * under the minimum: then the amount that applies is the minimum, which
     * is more than they agreed to, until they store an amount again.
     */
    public function mayChargeWithoutAClick(mixed $chosen): bool
    {
        return is_int($chosen) && $chosen >= $this->range()[0];
    }

    /** The reload amount in whole euros of a person on $level who chose none. Null when the level has no default reload. */
    public function defaultEurFor(string $level): ?int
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
     * is a list or holds anything but whole euros of at least one. An
     * empty map (`{}`) is a value: no level has a default reload. An empty
     * list (`[]`) is a list.
     *
     * @param array<array-key, mixed>|null $decoded the entries of the JSON object, null for a JSON list
     *
     * @return array<string, int>|null
     */
    private function defaultMap(?array $decoded): ?array
    {
        if (null === $decoded) {
            return null;
        }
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
