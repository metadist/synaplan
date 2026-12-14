<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Config\LayeredConfigResolver;
use Psr\Log\LoggerInterface;

/**
 * The chat model a seat with model classes starts on.
 *
 * It is resolved when a model is needed. Nothing is written at sign-up, so
 * an account that changes its plan gets the default of the new level at
 * once, and the default of the installation stays what it is. The order:
 *
 * 1. the model the person chose, if their seat and their group allow it
 * 2. the model the operator named for the level
 *    ({@see BillingSetting::SEAT_DEFAULT_CHAT}), if it can answer
 * 3. the default of the installation, if allowed
 * 4. the cheapest chat model the seat reaches
 *
 * A default an admin locked takes the place of the person's choice: it
 * comes first, and only the seat rule can refuse it. A chat default the
 * settings report as pinned in the environment comes first in the same
 * way: it is the one configured value there is, the seat uses it when it
 * reaches it, and the order goes on with the model of the level when it
 * does not. No variable pins a default model today: `DEFAULTMODEL` is not
 * a group {@see \App\Model\ConfigEnvOverride} lets a variable set.
 *
 * The model of a level is a chat model. A key that names a row of another
 * tag (an embedding row, a row that only reads pictures, an image row)
 * names no chat model for any level, limited or not: it is logged once
 * and the order goes on as if the level had no model of its own.
 *
 * {@see pick()} answers only for a chat default and only for a level the
 * seat rule names, in its classes or in its starting models. For every
 * other account it returns null and `ModelConfigService` goes on as
 * before. One chat turn asks for the default several times, so the answer
 * is worked out once and kept with the settings it came from
 * ({@see SeatModelRules::remembered()}): until the request ends, and for
 * as long as the level of the account and its configured defaults stay
 * what they were. That service calls it through
 * {@see \App\Service\Iam\Policy\GroupPolicyService::seatDefaultModel()},
 * which hands in the answer to "is this model allowed": this class must
 * not depend on the two services that need it.
 */
final readonly class SeatDefaultModel
{
    private const CONFIG_GROUP = 'DEFAULTMODEL';
    private const CAPABILITY = 'CHAT';
    private const CHAT_TAG = 'chat';

    /** Where a chat default comes from when it goes before the model of the level: the person, or a pin of the operator. */
    private const DECIDING_SOURCES = ['user', 'environment'];

    public function __construct(
        private SeatModelPolicy $policy,
        private SeatModelRules $rules,
        private ModelRepository $models,
        private LayeredConfigResolver $layers,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The id of the chat model the account starts on, or null when the
     * seat rule has nothing to say or none of its candidates can answer.
     *
     * @param \Closure(int, bool): bool $allowed whether the account may use a model id; the flag says
     *                                           the id is a default an admin locked
     * @param \Closure(int): ?int       $serving the id that answers for a model id right now (the model
     *                                           itself or its successor), or null when none can
     */
    public function pick(?int $userId, string $capability, \Closure $allowed, \Closure $serving): ?int
    {
        if (self::CAPABILITY !== strtoupper($capability)) {
            return null;
        }
        $seat = $this->policy->seatOf($userId);
        if (null === $seat) {
            return null;
        }
        $seatKey = $this->rules->defaultChatKey($seat);
        $limited = null !== $this->rules->classesOf($seat);
        if (null === $seatKey && !$limited) {
            return null;
        }
        // The stored defaults are read once per request, so asking for them again costs nothing.
        $stored = $this->layers->chain($userId, self::CONFIG_GROUP, self::CAPABILITY);

        return $this->rules->remembered(
            implode("\x1f", [$userId, $seat, ...$stored]),
            fn (): ?int => $this->choose($userId, $seat, $seatKey, $limited, $stored, $allowed, $serving),
        );
    }

    /**
     * Walks the order of the class comment and returns the first model
     * that is allowed and can answer.
     *
     * @param list<string>              $stored  the configured chat defaults as they are stored
     * @param \Closure(int, bool): bool $allowed
     * @param \Closure(int): ?int       $serving
     */
    private function choose(?int $userId, string $seat, ?string $seatKey, bool $limited, array $stored, \Closure $allowed, \Closure $serving): ?int
    {
        $configured = $this->configuredIds($stored);
        $locked = $this->layers->isLocked(self::CONFIG_GROUP, self::CAPABILITY, $userId);
        // The first configured value comes before the model of the level when somebody decided it
        // for this account: the person, an admin with a lock, or the operator with a pin.
        $decided = $locked || in_array($this->layers->source($userId, self::CONFIG_GROUP, self::CAPABILITY), self::DECIDING_SOURCES, true);
        $candidates = [];
        if ($decided && isset($configured[0])) {
            $candidates[] = [$configured[0], $locked];
        }
        $seatDefault = null === $seatKey ? null : $this->chatRowOf($seat, $seatKey);
        if (null !== $seatDefault) {
            $candidates[] = [$seatDefault, false];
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
     * The configured chat defaults of the account in their order: the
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
        $ids = [];
        foreach ($stored as $raw) {
            $raw = trim($raw);
            if (is_numeric($raw)) {
                $ids[] = 0 !== (int) $raw ? (int) $raw : null;
            } else {
                $ids[] = '' === $raw ? null : $this->models->findIdByCatalogKey($raw);
            }
        }

        return $ids;
    }

    /**
     * The id of the chat row the key of a level names, or null when it
     * names none here. The answer is the same for every account of the
     * level, so it is worked out once and kept with the settings
     * ({@see SeatModelRules::remembered()}), and a key that names no chat
     * row is logged once per request and not once per account.
     */
    private function chatRowOf(string $seat, string $key): ?int
    {
        return $this->rules->remembered("level\x1f".$seat, fn (): ?int => $this->idOfKey($seat, $key));
    }

    /**
     * The id of the chat row a catalog key names. The key comes in its
     * normal form ({@see SeatModelRules::normalKey()}), which is how the
     * catalog writes its own keys. A model added at runtime is found by
     * the key of its row, with or without the tag, among the chat rows.
     *
     * A key of the catalog can name a row of any tag. Such a row is no
     * chat model, whatever the account may use: it is logged with the
     * level and the id of the row, and null is the answer.
     */
    private function idOfKey(string $seat, string $key): ?int
    {
        $id = $this->models->findIdByCatalogKey($key);
        if (null === $id) {
            // No key of the catalog: a row added at runtime, looked for among the chat rows only.
            foreach ($this->models->findActiveByTag(self::CHAT_TAG) as $model) {
                $short = strtolower($model->getService()).':'.strtolower(str_replace(':', '-', $model->getProviderId()));
                if ($key === $short || $key === $short.':'.self::CHAT_TAG) {
                    return (int) $model->getId();
                }
            }

            return null;
        }

        // A key of the catalog: the row it names counts only when it is a chat row.
        $row = $this->models->find($id);
        if (!$row instanceof Model) {
            return null;
        }
        if (self::CHAT_TAG === strtolower($row->getTag())) {
            return $id;
        }

        $this->logger->warning('Billing setting {setting}: the model it names for {level} is no chat model and is passed over.', [
            'setting' => BillingSetting::SEAT_DEFAULT_CHAT->value,
            'level' => $seat,
            'model_id' => $id,
            'tag' => $row->getTag(),
        ]);

        return null;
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
            $this->models->findActiveByTag(self::CHAT_TAG),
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
