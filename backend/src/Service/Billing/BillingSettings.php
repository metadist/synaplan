<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Repository\ConfigRepository;
use Psr\Log\LoggerInterface;

/**
 * Reads the billing settings listed in {@see BillingSetting}.
 *
 * Three sources, in this order: the environment pin (`CONFIG_BILLING_<KEY>`),
 * the stored BCONFIG row of the installation, the default in code. A partner
 * who installs with the Helm chart sets the pin and never opens an admin
 * page, so the pin comes first.
 *
 * A value that cannot be read as the setting's kind is skipped and logged, and
 * the next source applies. A typo in a values file then never switches a
 * charge on or lifts a limit by accident.
 */
final readonly class BillingSettings
{
    /** BCONFIG rows of the installation itself, not of one user. */
    private const INSTALLATION_OWNER = 0;

    public function __construct(
        private ConfigRepository $configRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function bool(BillingSetting $setting): bool
    {
        return $this->resolve($setting, BillingSettingKind::Bool, self::asBool(...));
    }

    /**
     * A switch that fails closed. Like {@see bool()}, with one difference:
     * an environment pin that is set and is no boolean reads as off,
     * whatever is stored. For a switch whose "on" lets money move, an
     * operator who pins it off with a word this reader does not know must
     * not leave it on. Every other setting keeps the rule of the class.
     */
    public function boolOffWhenPinIsUnreadable(BillingSetting $setting): bool
    {
        $pin = trim((string) $this->configRepository->pinned(BillingSetting::GROUP, $setting->value));
        if ('' === $pin || null !== self::asBool($pin)) {
            return $this->bool($setting);
        }
        if (BillingSettingKind::Bool !== $setting->kind()) {
            throw new \LogicException(sprintf('Billing setting %s is a %s, not a %s.', $setting->name, $setting->kind()->value, BillingSettingKind::Bool->value));
        }

        $this->logger->warning('Billing setting {setting}: {source} is not a readable {kind}, so the switch is off.', [
            'setting' => $setting->value,
            'source' => $setting->envVar(),
            'kind' => BillingSettingKind::Bool->value,
        ]);

        return false;
    }

    public function int(BillingSetting $setting): int
    {
        return $this->resolve(
            $setting,
            BillingSettingKind::Int,
            static function (string $raw): ?int {
                $value = filter_var($raw, \FILTER_VALIDATE_INT);

                return false === $value ? null : $value;
            },
        );
    }

    public function float(BillingSetting $setting): float
    {
        return $this->resolve(
            $setting,
            BillingSettingKind::Float,
            static function (string $raw): ?float {
                if (!is_numeric($raw)) {
                    return null;
                }
                $value = (float) $raw;

                return is_finite($value) ? $value : null;
            },
        );
    }

    public function string(BillingSetting $setting): string
    {
        return $this->resolve($setting, BillingSettingKind::Text, static fn (string $raw): string => $raw);
    }

    /**
     * A JSON object or list, decoded. A scalar (`5`, `"x"`, `true`) is not a
     * readable value for a JSON setting.
     *
     * @return array<array-key, mixed>
     */
    public function json(BillingSetting $setting): array
    {
        return $this->resolve(
            $setting,
            BillingSettingKind::Json,
            static function (string $raw): ?array {
                $decoded = json_decode($raw, true);

                return is_array($decoded) ? $decoded : null;
            },
        );
    }

    /** The text as a boolean (`true`, `1`, `on`, `yes` and their opposites), or null when it is none. */
    private static function asBool(string $raw): ?bool
    {
        return filter_var($raw, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
    }

    /**
     * The first source that holds a readable value: pin, stored row, default.
     *
     * @template T
     *
     * @param callable(string): (T|null) $parse returns null for text that is not a value of this kind
     *
     * @return T
     */
    private function resolve(BillingSetting $setting, BillingSettingKind $kind, callable $parse): mixed
    {
        if ($setting->kind() !== $kind) {
            throw new \LogicException(sprintf('Billing setting %s is a %s, not a %s.', $setting->name, $setting->kind()->value, $kind->value));
        }

        $pinned = $this->readable($setting, $kind, $parse, $setting->envVar(), $this->configRepository->pinned(BillingSetting::GROUP, $setting->value));
        if (null !== $pinned) {
            return $pinned;
        }

        // The stored row is only looked up when the environment does not decide.
        $stored = $this->readable(
            $setting,
            $kind,
            $parse,
            'the stored setting',
            $this->configRepository->findByOwnerGroupAndSetting(self::INSTALLATION_OWNER, BillingSetting::GROUP, $setting->value)?->getValue(),
        );
        if (null !== $stored) {
            return $stored;
        }

        return $parse($setting->default())
            ?? throw new \LogicException(sprintf('The default of billing setting %s is not a %s.', $setting->name, $kind->value));
    }

    /**
     * The value of one source, or null when the source is empty or holds
     * text that is not a value of this kind. The second case is logged.
     *
     * @template T
     *
     * @param callable(string): (T|null) $parse
     *
     * @return T|null
     */
    private function readable(BillingSetting $setting, BillingSettingKind $kind, callable $parse, string $source, ?string $raw): mixed
    {
        $raw = trim((string) $raw);
        if ('' === $raw) {
            return null;
        }

        $value = $parse($raw);
        if (null === $value) {
            // The text itself is left out of the log line: it came from an operator's file.
            $this->logger->warning('Billing setting {setting}: {source} is not a readable {kind} and is ignored.', [
                'setting' => $setting->value,
                'source' => $source,
                'kind' => $kind->value,
            ]);
        }

        return $value;
    }
}
