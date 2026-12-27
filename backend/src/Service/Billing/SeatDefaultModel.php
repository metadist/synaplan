<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Repository\ModelRepository;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Model\PickerCapabilities;
use Psr\Log\LoggerInterface;

/**
 * The model a level starts on, for each capability a level can be given
 * one for ({@see SeatModelRules::startingCapabilities()}).
 *
 * It is resolved when a model is needed. Nothing is written at sign-up, so
 * an account that changes its plan gets the defaults of the new level at
 * once, and the defaults of the installation stay what they are. The
 * order:
 *
 * 1. the model somebody decided for the account: the person's own choice,
 *    or else the default of their group, if their seat and their group
 *    allow it
 * 2. the model the operator named for the level
 *    ({@see BillingSetting::SEAT_DEFAULT_MODELS}, and for a chat
 *    {@see BillingSetting::SEAT_DEFAULT_CHAT} before it), if it can answer
 * 3. the default of the installation, if allowed
 * 4. for a chat on a seat the model rule limits: the cheapest chat model
 *    the seat reaches
 *
 * A default an admin locked takes the place of the person's choice: it
 * comes first, and only the seat rule can refuse it. A default the
 * settings report as pinned in the environment comes first in the same
 * way: it is the one configured value there is, the account uses it when
 * it reaches it, and the order goes on with the model of the level when it
 * does not. No variable pins a default model today: `DEFAULTMODEL` is not
 * a group {@see \App\Model\ConfigEnvOverride} lets a variable set.
 *
 * The model of a level acts wherever plans are sold
 * ({@see SeatModelRules::defaultsAct()}), whether the model rule limits
 * the seats or not. Step 4 needs the rule: without it an account reaches
 * every model, and the caller goes on to the first usable one.
 *
 * The model of a level must serve the capability it is named for. A key
 * that names a row of another kind (an embedding row for a chat, a video
 * model that needs a picture for text-to-video) names no model for any
 * level: it is logged once and the order goes on as if the level had no
 * model of its own.
 *
 * {@see pick()} answers only for a level the settings name a model for,
 * and for a chat on a seat the rule limits. For every other account it
 * returns null and `ModelConfigService` goes on as before. One chat turn
 * asks for a default several times, so the answer is worked out once and
 * kept with the settings it came from ({@see SeatModelRules::remembered()}):
 * until the request ends, and for as long as the level of the account and
 * its configured defaults stay what they were. That service calls it
 * through {@see \App\Service\Iam\Policy\GroupPolicyService::seatDefaultModel()},
 * which hands in the answer to "is this model allowed": this class must
 * not depend on the two services that need it.
 */
final readonly class SeatDefaultModel
{
    private const CONFIG_GROUP = 'DEFAULTMODEL';
    private const CHAT = 'CHAT';

    /** Where a default comes from when it goes before the model of the level: the person, their group, or a pin of the operator. */
    private const DECIDING_SOURCES = ['user', 'group', 'environment'];

    public function __construct(
        private SeatModelPolicy $policy,
        private SeatModelRules $rules,
        private ModelRepository $models,
        private LayeredConfigResolver $layers,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The id of the model the account starts on for the capability, or
     * null when its level has nothing to say or none of its candidates can
     * answer.
     *
     * @param \Closure(int, bool): bool $allowed whether the account may use a model id; the flag says
     *                                           the id is a default an admin locked
     * @param \Closure(int): ?int       $serving the id that answers for a model id right now (the model
     *                                           itself or its successor), or null when none can
     */
    public function pick(?int $userId, string $capability, \Closure $allowed, \Closure $serving): ?int
    {
        $capability = strtoupper($capability);
        if (!in_array($capability, SeatModelRules::startingCapabilities(), true)) {
            return null;
        }
        $level = $this->policy->billedLevelOf($userId);
        if (null === $level) {
            return null;
        }
        $key = $this->rules->defaultKey($level, $capability);
        // Only a chat on a seat the rule limits is given the cheapest model it reaches when nothing else answers.
        $limited = self::CHAT === $capability && $this->rules->active() && SeatModelPolicy::limitsLevel($level);
        if (null === $key && !$limited) {
            return null;
        }
        // The stored defaults are read once per request, so asking for them again costs nothing.
        $stored = $this->layers->chain($userId, self::CONFIG_GROUP, $capability);

        return $this->rules->remembered(
            implode("\x1f", [$userId, $level, $capability, ...$stored]),
            fn (): ?int => $this->choose($userId, $level, $capability, $key, $limited, $stored, $allowed, $serving),
        );
    }

    /**
     * The model of the level when it is what the account is configured to
     * use for the capability: nobody decided another one for the account
     * (no choice of the person, no default of their group, no lock), the
     * account may use it, and it can answer. Null in every other case, and
     * the stored defaults then say what is configured.
     *
     * {@see pick()} goes on to the next candidate when a model cannot
     * answer. This does not: a reader of the configured default wants the
     * binding and nothing in its place
     * ({@see \App\Service\ModelConfigService::getConfiguredDefaultModel()}).
     *
     * @param \Closure(int, bool): bool $allowed
     * @param \Closure(int): ?int       $serving
     */
    public function configured(?int $userId, string $capability, \Closure $allowed, \Closure $serving): ?int
    {
        $capability = strtoupper($capability);
        $ofLevel = $this->packageModel($userId, $capability);
        if (null === $ofLevel || $this->isDecided($userId, $capability)) {
            return null;
        }

        return $allowed($ofLevel, false) ? $serving($ofLevel) : null;
    }

    /**
     * The level of the account when the settings name starting models for
     * it on this installation, else null. The AI Models page names it on
     * the button that takes the account back to them.
     */
    public function packageOf(?int $userId): ?string
    {
        $level = $this->policy->billedLevelOf($userId);

        return null !== $level && $this->rules->namesDefaultsFor($level) ? $level : null;
    }

    /**
     * The id of the row the level of the account starts on for the
     * capability, whether the account uses it right now or not. Null when
     * the settings name none, or name a row that does not serve it.
     */
    public function packageModel(?int $userId, string $capability): ?int
    {
        $capability = strtoupper($capability);
        $level = $this->policy->billedLevelOf($userId);
        $key = null === $level ? null : $this->rules->defaultKey($level, $capability);

        return null === $level || null === $key ? null : $this->rowOf($level, $capability, $key);
    }

    /**
     * Walks the order of the class comment and returns the first model
     * that is allowed and can answer.
     *
     * @param list<string>              $stored  the configured defaults of the capability as they are stored
     * @param \Closure(int, bool): bool $allowed
     * @param \Closure(int): ?int       $serving
     */
    private function choose(?int $userId, string $level, string $capability, ?string $key, bool $limited, array $stored, \Closure $allowed, \Closure $serving): ?int
    {
        $configured = $this->configuredIds($stored);
        $locked = $this->layers->isLocked(self::CONFIG_GROUP, $capability, $userId);
        $decided = $this->isDecided($userId, $capability);
        $candidates = [];
        if ($decided && isset($configured[0])) {
            $candidates[] = [$configured[0], $locked];
        }
        $ofLevel = null === $key ? null : $this->rowOf($level, $capability, $key);
        if (null !== $ofLevel) {
            $candidates[] = [$ofLevel, false];
        }
        foreach (array_slice($configured, $decided ? 1 : 0) as $modelId) {
            if (null !== $modelId) {
                $candidates[] = [$modelId, false];
            }
        }

        foreach ($candidates as [$modelId, $lockedDefault]) {
            $answer = $allowed($modelId, $lockedDefault) ? $serving($modelId) : null;
            if (null !== $answer) {
                return $answer;
            }
        }

        return $limited ? $this->cheapest($allowed, $serving) : null;
    }

    /**
     * Whether the first configured value comes before the model of the
     * level, because somebody decided it for this account: the person,
     * their group, an admin with a lock, or the operator with a pin.
     */
    private function isDecided(?int $userId, string $capability): bool
    {
        return $this->layers->isLocked(self::CONFIG_GROUP, $capability, $userId)
            || in_array($this->layers->source($userId, self::CONFIG_GROUP, $capability), self::DECIDING_SOURCES, true);
    }

    /**
     * The configured defaults of the account in their order: the
     * person's, the group's, the installation's. A stored value that names
     * no model keeps its place as null, so the first entry is always the
     * first stored value.
     *
     * @param list<string> $stored
     *
     * @return list<int|null>
     */
    private function configuredIds(array $stored): array
    {
        return array_map($this->models->findIdByStoredReference(...), $stored);
    }

    /**
     * The id of the row the key of a level names for a capability, or null
     * when it names none here. The answer is the same for every account of
     * the level, so it is worked out once and kept with the settings
     * ({@see SeatModelRules::remembered()}), and a key that names a row of
     * another kind is logged once per request and not once per account.
     */
    private function rowOf(string $level, string $capability, string $key): ?int
    {
        return $this->rules->remembered("level\x1f".$level."\x1f".$capability, fn (): ?int => $this->idOfKey($level, $capability, $key));
    }

    /**
     * The id of the row a catalog key names for a capability. The key
     * comes in its normal form ({@see SeatModelRules::normalKey()}), which
     * is how the catalog writes its own keys. A model added at runtime is
     * found by the key of its row, with or without the tag, among the rows
     * of the tag the capability runs on.
     *
     * A key of the catalog can name a row of any tag. A row that does not
     * serve the capability is no model for it, whatever the account may
     * use: it is logged with the level and the id of the row, and null is
     * the answer.
     */
    private function idOfKey(string $level, string $capability, string $key): ?int
    {
        $tag = ModelCatalog::CAPABILITY_TAGS[$capability] ?? null;
        if (null === $tag) {
            return null;
        }
        $id = $this->models->findIdByCatalogKey($key);
        if (null === $id) {
            // No key of the catalog: a row added at runtime, looked for among the rows of the tag only.
            foreach ($this->models->findActiveByTag($tag) as $model) {
                $short = strtolower($model->getService()).':'.strtolower(str_replace(':', '-', $model->getProviderId()));
                if (($key === $short || $key === $short.':'.$tag) && self::serves($model, $tag, $capability)) {
                    return (int) $model->getId();
                }
            }

            return null;
        }

        // A key of the catalog: the row it names counts only when it serves the capability.
        $row = $this->models->find($id);
        if (!$row instanceof Model) {
            return null;
        }
        if (self::serves($row, $tag, $capability)) {
            return $id;
        }

        $this->logger->warning('Billing setting {setting}: the model it names for {level} does not serve {capability} and is passed over.', [
            'setting' => (self::CHAT === $capability && null !== $this->rules->defaultChatKey($level) ? BillingSetting::SEAT_DEFAULT_CHAT : BillingSetting::SEAT_DEFAULT_MODELS)->value,
            'level' => $level,
            'capability' => $capability,
            'model_id' => $id,
            'tag' => $row->getTag(),
        ]);

        return null;
    }

    /**
     * Whether a row serves a capability: it has the tag the capability
     * runs on, and the AI Models page offers it there. A video model that
     * needs a picture has the tag of text-to-video and does not serve it.
     */
    private static function serves(Model $model, string $tag, string $capability): bool
    {
        return $tag === strtolower($model->getTag())
            && in_array($capability, PickerCapabilities::forTag(strtoupper($model->getTag()), $model->getFeatures()), true);
    }

    /**
     * The cheapest chat model the account may use that can answer: by
     * output price, then input price, then id. Only rows a person could
     * pick are candidates, and only rows with a known price above zero. A
     * row without a price is not known to be cheap.
     *
     * @param \Closure(int, bool): bool $allowed
     * @param \Closure(int): ?int       $serving
     */
    private function cheapest(\Closure $allowed, \Closure $serving): ?int
    {
        $rows = array_values(array_filter(
            $this->models->findActiveByTag(ModelCatalog::CAPABILITY_TAGS[self::CHAT]),
            static fn (Model $model): bool => 1 === $model->getSelectable() && $model->getPriceOut() > 0.0 && $model->isPriceKnown(),
        ));
        usort($rows, static fn (Model $a, Model $b): int => [$a->getPriceOut(), $a->getPriceIn(), $a->getId()] <=> [$b->getPriceOut(), $b->getPriceIn(), $b->getId()]);

        foreach ($rows as $model) {
            $modelId = (int) $model->getId();
            $answer = $allowed($modelId, false) ? $serving($modelId) : null;
            if (null !== $answer) {
                return $answer;
            }
        }

        return null;
    }
}
