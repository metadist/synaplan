<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Model\AccountLevel;
use App\Model\ModelCatalog;
use App\Model\ModelClass;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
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
 * `BILLING/SEAT_MODEL_RULES` on ({@see active()}). The switch fails to
 * off: an environment pin that is set and is no boolean switches the rule
 * off, whatever is stored.
 *
 * A model check runs many times in one request, so each value is read once
 * and kept until {@see reset()}. The container calls it between requests
 * and between worker jobs, so a changed setting holds from the next request
 * on. A command that runs for hours and never comes back to the container
 * is bound by time instead: a value is kept for at most
 * {@see KEEP_SECONDS} and then read again.
 */
final class SeatModelRules implements ResetInterface
{
    /** The longest a value read here is used without being read again, in seconds. */
    public const KEEP_SECONDS = 5;

    private ?bool $active = null;

    /** @var array<string, list<ModelClass>>|null */
    private ?array $classes = null;

    /** @var array<string, ModelClass>|null */
    private ?array $overrides = null;

    /** @var array{0: float, 1: float}|null */
    private ?array $limits = null;

    /** @var array<string, string>|null */
    private ?array $defaultChat = null;

    /** @var array<string, int|null> answers computed from these settings, by the key of who asked */
    private array $answers = [];

    /** The second the oldest kept value was read in, or null when nothing is kept. */
    private ?int $readAt = null;

    /** @var list<string>|null the tags the catalog in code knows */
    private static ?array $catalogTags = null;

    public function __construct(
        private readonly BillingService $billing,
        private readonly BillingSettings $settings,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock = new Clock(),
    ) {
    }

    /**
     * Forgets every value read and every answer kept. The container calls
     * this between two requests, so a changed setting holds from the next
     * request on.
     */
    public function reset(): void
    {
        $this->active = null;
        $this->classes = null;
        $this->overrides = null;
        $this->limits = null;
        $this->defaultChat = null;
        $this->answers = [];
        $this->readAt = null;
    }

    /**
     * Whether a seat reaches only its model classes: Stripe billing is
     * configured and the switch is on. A pin that cannot be read as a
     * boolean means off, and {@see BillingSettings} logs it: an operator
     * who pins the switch means to decide it, and off is the state in
     * which nobody is refused a model.
     */
    public function active(): bool
    {
        $this->dropWhatIsOld();

        return $this->active ??= $this->billing->isEnabled() && $this->settings->boolOffWhenPinIsUnreadable(BillingSetting::SEAT_MODEL_RULES);
    }

    /**
     * An answer that was computed from these settings, kept exactly as
     * long as they are. {@see SeatDefaultModel} keeps the model an account
     * starts on here, so a chat turn that asks for it several times works
     * it out once.
     *
     * @param \Closure(): ?int $compute
     */
    public function remembered(string $key, \Closure $compute): ?int
    {
        $this->dropWhatIsOld();
        if (!array_key_exists($key, $this->answers)) {
            $this->answers[$key] = $compute();
        }

        return $this->answers[$key];
    }

    /**
     * A catalog key in the one form keys are compared in: lower case, the
     * service first, the tag last when the last part is a tag the catalog
     * knows, and what stands between as the provider id with its colons
     * written as dashes. So `ollama:gpt-oss:120b` and
     * `ollama:gpt-oss-120b` are the same key.
     */
    public static function normalKey(string $key): string
    {
        $parts = explode(':', strtolower(trim($key)));
        $service = (string) array_shift($parts);
        $tag = count($parts) > 1 && in_array(end($parts), self::catalogTags(), true) ? array_pop($parts) : null;

        return $service.':'.implode('-', $parts).(null === $tag ? '' : ':'.$tag);
    }

    /**
     * The classes a level may use, or null when the setting does not name
     * the level: such a level may use every class.
     *
     * @return list<ModelClass>|null
     */
    public function classesOf(string $level): ?array
    {
        $this->dropWhatIsOld();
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
     * most exact key first, each in the normal form ({@see normalKey()}).
     */
    public function overrideFor(string ...$keys): ?ModelClass
    {
        $this->dropWhatIsOld();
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
        $this->dropWhatIsOld();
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
        $this->dropWhatIsOld();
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
     * not a level this map can name: it always reaches every model. The
     * classes of a level are a JSON list: an object in that place is no
     * list, whatever its keys are.
     *
     * @param array<array-key, mixed>|null $decoded the entries of the JSON object, null for a JSON list
     *
     * @return array<string, list<ModelClass>>|null
     */
    private static function classMap(?array $decoded): ?array
    {
        if (null === $decoded || [] === $decoded) {
            return null;
        }
        $map = [];
        // Every entry has to be a level with at least one class.
        foreach ($decoded as $level => $names) {
            if (!is_string($level) || !in_array(strtoupper($level), AccountLevel::ASSIGNABLE, true) || !is_array($names) || !array_is_list($names) || [] === $names) {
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
     * The decoded override map with catalog keys in their normal form
     * ({@see normalKey()}), or null when it is a list or holds anything
     * but a class under a catalog key (`service:providerid`, with or
     * without `:tag`). An empty map (`{}`) is a value: no model has an
     * override. An empty list (`[]`) is a list.
     *
     * @param array<array-key, mixed>|null $decoded the entries of the JSON object, null for a JSON list
     *
     * @return array<string, ModelClass>|null
     */
    private static function overrideMap(?array $decoded): ?array
    {
        if (null === $decoded) {
            return null;
        }
        $map = [];
        foreach ($decoded as $key => $name) {
            $class = self::classNamed($name);
            if (!is_string($key) || !self::isCatalogKey($key) || null === $class) {
                return null;
            }
            $map[self::normalKey($key)] = $class;
        }

        return $map;
    }

    /**
     * The decoded map of starting chat models with upper-case level codes
     * and catalog keys in their normal form ({@see normalKey()}), or null
     * when it is a list, names a level no account can be given, or holds
     * anything but a catalog key. ADMIN is not a level this map can name,
     * as in {@see classMap()}: an administrator starts on the default of
     * the installation. An empty map (`{}`) is a value: no level has a
     * starting model of its own. An empty list (`[]`) is a list.
     *
     * @param array<array-key, mixed>|null $decoded the entries of the JSON object, null for a JSON list
     *
     * @return array<string, string>|null
     */
    private static function defaultChatMap(?array $decoded): ?array
    {
        if (null === $decoded) {
            return null;
        }
        $map = [];
        foreach ($decoded as $level => $key) {
            if (!is_string($level) || !in_array(strtoupper($level), AccountLevel::ASSIGNABLE, true) || !is_string($key) || !self::isCatalogKey($key)) {
                return null;
            }
            $map[strtoupper($level)] = self::normalKey($key);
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
     * The tags of the catalog in code, lower case. A key ends in a tag
     * only when its last part is one of them: a provider id may hold a
     * colon itself.
     *
     * @return list<string>
     */
    private static function catalogTags(): array
    {
        return self::$catalogTags ??= array_values(array_unique(array_map(
            static fn (array $row): string => strtolower((string) ($row['tag'] ?? '')),
            ModelCatalog::all(),
        )));
    }

    /**
     * Forgets every kept value once the oldest is {@see KEEP_SECONDS} old.
     * This bounds a process that the container does not reset. A request
     * that runs longer than that reads its values once more, and a
     * setting changed in between holds from there on.
     */
    private function dropWhatIsOld(): void
    {
        $now = $this->clock->now()->getTimestamp();
        if (null !== $this->readAt && $now - $this->readAt >= self::KEEP_SECONDS) {
            $this->reset();
        }
        $this->readAt ??= $now;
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
