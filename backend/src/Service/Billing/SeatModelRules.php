<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Model\AccountLevel;
use App\Model\ModelCatalog;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The operator's settings for the models a seat reaches, as
 * {@see SeatModelPolicy} and {@see SeatDefaultModel} may use them.
 *
 * Every value comes through {@see BillingSettings}, so the environment pin
 * (`CONFIG_BILLING_…`) wins over the stored BCONFIG row and that over the
 * default. This class adds the rules a value has to meet beyond its kind.
 * A value that breaks one is logged and ignored as a whole, and the default
 * in code applies. So a typo never opens every model to a seat and never
 * closes every model: an empty list of frontier services, a service name
 * with characters no service has, a plan model under something that is no
 * catalog key, and a plan that is not `EDU`, `CORE`, `PRO` or `NONE` all
 * give the default.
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

    /** The plan of a model that no plan reaches. */
    public const NOT_OFFERED = 'NONE';

    /** The plan of a model of a frontier service that the setting does not name. */
    public const UNASSIGNED_PLAN = 'PRO';

    /** What a service name may hold: the catalog names services in letters, digits, spaces, dots, dashes and underscores. */
    private const SERVICE_NAME = '/^[a-z0-9][a-z0-9 ._-]*$/';

    private ?bool $active = null;

    /** @var list<string>|null */
    private ?array $frontier = null;

    /** @var array<string, string>|null */
    private ?array $planModels = null;

    /** @var array<string, string>|null */
    private ?array $defaultChat = null;

    /** @var array<string, int|null> answers computed from these settings, by the key of who asked */
    private array $answers = [];

    /** The second the oldest kept value was read in, or null when nothing is kept. */
    private ?int $readAt = null;

    /** @var list<string>|null the tags the catalog in code knows */
    private static ?array $catalogTags = null;

    /** @var list<string>|null the services the catalog in code knows */
    private static ?array $catalogServices = null;

    /**
     * @param list<string>|null $knownServices the services a model can belong to, in normal form; null for the services of the catalog in code
     */
    public function __construct(
        private readonly BillingService $billing,
        private readonly BillingSettings $settings,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock = new Clock(),
        private readonly ?array $knownServices = null,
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
        $this->frontier = null;
        $this->planModels = null;
        $this->defaultChat = null;
        $this->answers = [];
        $this->readAt = null;
    }

    /**
     * Whether a seat reaches only the models of its plan: Stripe billing is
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
     * The services whose models a plan reaches only when they are assigned
     * to it, in the normal form of a service name
     * ({@see ModelCatalog::normalizeProvider()}). The models of every other
     * service are open to every plan.
     *
     * @return list<string>
     */
    public function frontierServices(): array
    {
        $this->dropWhatIsOld();
        if (null === $this->frontier) {
            $services = self::serviceList($this->settings->string(BillingSetting::FRONTIER_SERVICES));
            if (null === $services) {
                $this->ignored(BillingSetting::FRONTIER_SERVICES, 'is not a comma-separated list of service names');
                $services = self::serviceList(BillingSetting::FRONTIER_SERVICES->default()) ?? [];
            } else {
                $this->warnOfUnknownServices($services);
            }
            $this->frontier = $services;
        }

        return $this->frontier;
    }

    /**
     * The lowest plan that reaches a model: `EDU`, `CORE`, `PRO`, or
     * {@see NOT_OFFERED} when no plan does. Null for a model of a service
     * that is not a frontier service: every plan reaches it. A model of a
     * frontier service that the setting does not name is for
     * {@see UNASSIGNED_PLAN} only, so a new model never lands in a cheaper
     * plan by itself.
     */
    public function planOf(string $service, string $providerId): ?string
    {
        if (!in_array(ModelCatalog::normalizeProvider($service), $this->frontierServices(), true)) {
            return null;
        }

        return $this->planModels()[self::planKey(ModelCatalog::shortKeyOf($service, $providerId))] ?? self::UNASSIGNED_PLAN;
    }

    /**
     * The plan of each model the setting names, by catalog key without a
     * tag. One model has one plan, so its chat row and its vision row go
     * together.
     *
     * @return array<string, string>
     */
    public function planModels(): array
    {
        $this->dropWhatIsOld();
        if (null === $this->planModels) {
            $map = self::planMap($this->settings->json(BillingSetting::PLAN_MODELS));
            if (null === $map) {
                $this->ignored(BillingSetting::PLAN_MODELS, 'is not an object of catalog keys and plans (EDU, CORE, PRO, NONE)');
                $map = self::planMap(self::defaultOf(BillingSetting::PLAN_MODELS)) ?? [];
            }
            $this->planModels = $map;
        }

        return $this->planModels;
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
     * The service names of a comma-separated list in their normal form,
     * or null when the list names none or a name holds characters no
     * service name has. No frontier service at all would open every model
     * to every seat, which is what the switch is for.
     *
     * @return list<string>|null
     */
    private static function serviceList(string $text): ?array
    {
        $services = [];
        foreach (explode(',', $text) as $name) {
            $service = ModelCatalog::normalizeProvider($name);
            if ('' === $service) {
                continue;
            }
            if (1 !== preg_match(self::SERVICE_NAME, $service)) {
                return null;
            }
            $services[$service] = true;
        }

        return [] === $services ? null : array_keys($services);
    }

    /**
     * The decoded map of plan models with catalog keys in their normal
     * form without a tag and plans in upper case, or null when it is a
     * list or holds anything but a plan under a catalog key. An empty map
     * (`{}`) is a value: every model of a frontier service is for PRO
     * only. An empty list (`[]`) is a list.
     *
     * @param array<array-key, mixed>|null $decoded the entries of the JSON object, null for a JSON list
     *
     * @return array<string, string>|null
     */
    private static function planMap(?array $decoded): ?array
    {
        if (null === $decoded) {
            return null;
        }
        $map = [];
        foreach ($decoded as $key => $plan) {
            $plan = is_string($plan) ? strtoupper(trim($plan)) : '';
            if (!is_string($key) || !self::isCatalogKey($key) || !in_array($plan, [...AccountLevel::SEATS, self::NOT_OFFERED], true)) {
                return null;
            }
            $map[self::planKey(self::untagged(self::normalKey($key)))] = $plan;
        }

        return $map;
    }

    /**
     * A key without a tag with its service spelled as the frontier list
     * spells it ({@see ModelCatalog::normalizeProvider()}), so a model of
     * a service written another way ("Hugging Face") finds its plan.
     */
    private static function planKey(string $untaggedKey): string
    {
        [$service, $model] = explode(':', $untaggedKey, 2) + [1 => ''];

        return ModelCatalog::normalizeProvider($service).':'.$model;
    }

    /** A key in its normal form without the tag at its end, if it has one. */
    private static function untagged(string $normalKey): string
    {
        $parts = explode(':', $normalKey);

        return count($parts) > 2 ? $parts[0].':'.$parts[1] : $normalKey;
    }

    /**
     * The decoded map of starting chat models with upper-case level codes
     * and catalog keys in their normal form ({@see normalKey()}), or null
     * when it is a list, names a level no account can be given, or holds
     * anything but a catalog key. ADMIN is not a level this map can name:
     * an administrator starts on the default of the installation. An empty map (`{}`) is a value: no level has a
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
    /**
     * A frontier service that no model has is most likely a typo, and the
     * models of the service meant stay open to every seat. The name still
     * counts: models added by hand may carry it.
     *
     * @param list<string> $services
     */
    private function warnOfUnknownServices(array $services): void
    {
        $known = $this->knownServices ?? self::$catalogServices ??= array_values(array_unique(array_map(
            static fn (array $row): string => ModelCatalog::normalizeProvider((string) ($row['service'] ?? '')),
            ModelCatalog::all(),
        )));
        $unknown = array_diff($services, $known);
        if ([] !== $unknown) {
            $this->logger->warning('Billing setting {setting} names {services}, which no model of the catalog has. A misspelled name leaves the models of the service it meant open to every seat.', [
                'setting' => BillingSetting::FRONTIER_SERVICES->value,
                'services' => implode(', ', $unknown),
            ]);
        }
    }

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
