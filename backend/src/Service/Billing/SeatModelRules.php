<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Model\AccountLevel;
use App\Model\ModelClass;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The operator's settings for the model classes of a seat, as
 * {@see SeatModelPolicy} and {@see SeatDefaultModel} may use them.
 *
 * Every value comes through {@see BillingSettings}, so the environment pin
 * (`CONFIG_BILLING_…`) wins over the stored BCONFIG row and that over the
 * default. This class adds the rules a value has to meet beyond its kind.
 * A value that breaks one is logged and ignored as a whole, and the default
 * in code applies. So a typo never opens every model to a seat and never
 * closes every model: a level that does not exist, a class that does not
 * exist, a level with an empty list, a list where an object belongs, a
 * limit at or below zero, and a basic limit that is not below the frontier
 * limit all give the default.
 *
 * The rule acts only on an installation that bills through Stripe and has
 * `BILLING/SEAT_MODEL_RULES` on ({@see active()}).
 *
 * A model check runs many times in one request, so each value is read once
 * and kept until {@see reset()}. The container calls it between requests
 * and between worker jobs, so a changed setting holds from the next request
 * on.
 */
final class SeatModelRules implements ResetInterface
{
    private ?bool $active = null;

    /** @var array<string, list<ModelClass>>|null */
    private ?array $classes = null;

    /** @var array<string, ModelClass>|null */
    private ?array $overrides = null;

    /** @var array{0: float, 1: float}|null */
    private ?array $limits = null;

    /** @var array<string, string>|null */
    private ?array $defaultChat = null;

    public function __construct(
        private readonly BillingService $billing,
        private readonly BillingSettings $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function reset(): void
    {
        $this->active = null;
        $this->classes = null;
        $this->overrides = null;
        $this->limits = null;
        $this->defaultChat = null;
    }

    /** Whether a seat reaches only its model classes: Stripe billing is configured and the switch is on. */
    public function active(): bool
    {
        return $this->active ??= $this->billing->isEnabled() && $this->settings->bool(BillingSetting::SEAT_MODEL_RULES);
    }

    /**
     * The classes a level may use, or null when the setting does not name
     * the level: such a level may use every class.
     *
     * @return list<ModelClass>|null
     */
    public function classesOf(string $level): ?array
    {
        if (null === $this->classes) {
            $map = self::classMap($this->settings->json(BillingSetting::SEAT_MODEL_CLASSES));
            if (null === $map) {
                $this->ignored(BillingSetting::SEAT_MODEL_CLASSES, 'is not an object of level codes and lists of model classes');
                $map = self::classMap(self::defaultOf(BillingSetting::SEAT_MODEL_CLASSES)) ?? [];
            }
            $this->classes = $map;
        }

        return $this->classes[strtoupper($level)] ?? null;
    }

    /**
     * The class an override gives a model, or null when none names it.
     * The first key that has an override wins, so the caller passes the
     * most exact key first.
     */
    public function overrideFor(string ...$keys): ?ModelClass
    {
        if (null === $this->overrides) {
            $map = self::overrideMap($this->settings->json(BillingSetting::MODEL_CLASS_OVERRIDES));
            if (null === $map) {
                $this->ignored(BillingSetting::MODEL_CLASS_OVERRIDES, 'is not an object of catalog keys and model classes');
                $map = self::overrideMap(self::defaultOf(BillingSetting::MODEL_CLASS_OVERRIDES)) ?? [];
            }
            $this->overrides = $map;
        }
        foreach ($keys as $key) {
            $class = $this->overrides[strtolower(trim($key))] ?? null;
            if (null !== $class) {
                return $class;
            }
        }

        return null;
    }

    /** The output price in US dollars per million tokens at or under which a model is basic. */
    public function basicMaxOutUsd(): float
    {
        return $this->limits()[0];
    }

    /** The output price in US dollars per million tokens at or above which a model is frontier. */
    public function frontierMinOutUsd(): float
    {
        return $this->limits()[1];
    }

    /** The catalog key of the chat model a level starts on, or null when the setting names none for it. */
    public function defaultChatKey(string $level): ?string
    {
        if (null === $this->defaultChat) {
            $map = self::defaultChatMap($this->settings->json(BillingSetting::SEAT_DEFAULT_CHAT));
            if (null === $map) {
                $this->ignored(BillingSetting::SEAT_DEFAULT_CHAT, 'is not an object of level codes and catalog keys');
                $map = self::defaultChatMap(self::defaultOf(BillingSetting::SEAT_DEFAULT_CHAT)) ?? [];
            }
            $this->defaultChat = $map;
        }

        return $this->defaultChat[strtoupper($level)] ?? null;
    }

    /**
     * The basic limit and the frontier limit. A limit at or below zero
     * counts as not set. A basic limit that is not below the frontier limit
     * counts as not set for both, because a price would then be basic and
     * frontier at once.
     *
     * @return array{0: float, 1: float}
     */
    private function limits(): array
    {
        if (null !== $this->limits) {
            return $this->limits;
        }
        $basic = $this->limit(BillingSetting::BASIC_MAX_OUT_USD);
        $frontier = $this->limit(BillingSetting::FRONTIER_MIN_OUT_USD);
        if ($basic >= $frontier) {
            $this->ignored(BillingSetting::BASIC_MAX_OUT_USD, 'is not below '.BillingSetting::FRONTIER_MIN_OUT_USD->value);
            $this->ignored(BillingSetting::FRONTIER_MIN_OUT_USD, 'is not above '.BillingSetting::BASIC_MAX_OUT_USD->value);
            $basic = (float) BillingSetting::BASIC_MAX_OUT_USD->default();
            $frontier = (float) BillingSetting::FRONTIER_MIN_OUT_USD->default();
        }

        return $this->limits = [$basic, $frontier];
    }

    /** One limit: the setting, or its default when it is not above zero. */
    private function limit(BillingSetting $setting): float
    {
        $value = $this->settings->float($setting);
        if ($value > 0.0) {
            return $value;
        }
        $this->ignored($setting, 'is not above zero');

        return (float) $setting->default();
    }

    /**
     * The decoded class map with upper-case level codes, or null when it
     * is empty or a list, names a level no account can be given, or holds
     * anything but a non-empty list of classes. An empty map would open
     * every model to every seat, which is what the switch is for. ADMIN is
     * not a level this map can name: it always reaches every model.
     *
     * @param array<array-key, mixed> $decoded
     *
     * @return array<string, list<ModelClass>>|null
     */
    private static function classMap(array $decoded): ?array
    {
        if ([] === $decoded) {
            return null;
        }
        $map = [];
        // Every entry has to be a level with at least one class.
        foreach ($decoded as $level => $names) {
            if (!is_string($level) || !in_array(strtoupper($level), AccountLevel::ASSIGNABLE, true) || !is_array($names) || [] === $names) {
                return null;
            }
            $named = [];
            foreach ($names as $name) {
                $class = self::classNamed($name);
                if (null === $class) {
                    return null;
                }
                $named[$class->value] = true;
            }
            // Cheapest first, whatever the order in the setting.
            $map[strtoupper($level)] = array_values(array_filter(ModelClass::cases(), static fn (ModelClass $class): bool => isset($named[$class->value])));
        }

        return $map;
    }

    /**
     * The decoded override map with lower-case catalog keys, or null when
     * it is a list or holds anything but a class under a catalog key
     * (`service:providerid`, with or without `:tag`). An empty map is a
     * value: no model has an override.
     *
     * @param array<array-key, mixed> $decoded
     *
     * @return array<string, ModelClass>|null
     */
    private static function overrideMap(array $decoded): ?array
    {
        $map = [];
        foreach ($decoded as $key => $name) {
            $class = self::classNamed($name);
            if (!is_string($key) || !self::isCatalogKey($key) || null === $class) {
                return null;
            }
            $map[strtolower(trim($key))] = $class;
        }

        return $map;
    }

    /**
     * The decoded map of starting chat models with upper-case level codes,
     * or null when it is a list, names a level that does not exist, or
     * holds anything but a catalog key. An empty map is a value: no level
     * has a starting model of its own.
     *
     * @param array<array-key, mixed> $decoded
     *
     * @return array<string, string>|null
     */
    private static function defaultChatMap(array $decoded): ?array
    {
        $map = [];
        foreach ($decoded as $level => $key) {
            if (!is_string($level) || !AccountLevel::known($level) || !is_string($key) || !self::isCatalogKey($key)) {
                return null;
            }
            $map[strtoupper($level)] = strtolower(trim($key));
        }

        return $map;
    }

    private static function classNamed(mixed $name): ?ModelClass
    {
        return is_string($name) ? ModelClass::tryFrom(strtolower(trim($name))) : null;
    }

    /** Whether the text has the shape of a catalog key: a service, a colon, a provider id. */
    private static function isCatalogKey(string $key): bool
    {
        $parts = explode(':', trim($key));

        return count($parts) >= 2 && '' !== $parts[0] && '' !== $parts[1];
    }

    /**
     * The default of a JSON setting, decoded.
     *
     * @return array<array-key, mixed>
     */
    private static function defaultOf(BillingSetting $setting): array
    {
        return (array) json_decode($setting->default(), true);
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
