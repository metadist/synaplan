<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Model;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Model\ModelCatalog;
use App\Model\ModelClass;
use App\Repository\UserRepository;

/**
 * Which models a seat reaches: EDU the basic class, CORE basic and
 * regular, every other level everything.
 *
 * A chat or vision model has a class by what its output costs
 * ({@see classOf()}); the level of the account names the classes it may use
 * ({@see BillingSetting::SEAT_MODEL_CLASSES}). Media, speech, embedding
 * and internal tool models have no class. Used for what they are, they are
 * limited by the usage budget, never by this rule.
 *
 * A row without a class does not stand in for one that has a class. A
 * step that asks for a chat or a vision model (the chat turn, sorting,
 * analysis, reading a picture, and the other capabilities that
 * {@see ModelCatalog::CAPABILITY_TAGS} maps to those two tags) runs on a
 * row tagged `chat` or `pic2text` for a seat with classes. Any other row
 * named for such a step is refused, whatever it costs, so naming the
 * memory row of a model does not reach past the class of its chat row.
 *
 * The rule acts only on an installation that bills through Stripe and has
 * `BILLING/SEAT_MODEL_RULES` on. Everywhere else every method here allows
 * everything, so a self-hosted installation is unchanged.
 *
 * Nothing calls this at the place where a model is picked. The methods of
 * {@see \App\Service\Iam\Policy\GroupPolicyService} that answer "may
 * this account use this model" ask it, and
 * {@see \App\Service\Iam\Policy\ModelAllowListGuard} asks it first for a
 * model an API request names. It depends on neither of them, nor on
 * `ModelConfigService`, which both need it.
 */
final readonly class SeatModelPolicy
{
    /** The tags that have a class: chat models and the vision models that read a picture. */
    private const CLASSIFIED_TAGS = ['chat', 'pic2text'];

    /** The price unit of a token price. A price in any other unit says nothing about the class. */
    private const PER_MILLION_TOKENS = 'per1m';

    public function __construct(
        private SeatModelRules $rules,
        private UserRepository $users,
        private PlanAvailability $plans,
    ) {
    }

    /** Whether the rule acts on this installation at all. */
    public function isActive(): bool
    {
        return $this->rules->active();
    }

    /**
     * The class of a model, or null for a tag the rule leaves alone.
     *
     * An override names the class whatever the model costs. Otherwise the
     * output price in US dollars per million tokens decides, and both
     * limits count as inside: a price at the frontier limit is frontier, a
     * price at the basic limit is basic. A row without a price, with a
     * price of zero or with a price in another unit is regular, so an
     * unknown price never lands in the cheapest seat by accident.
     */
    public function classOf(Model $model): ?ModelClass
    {
        if (!in_array(strtolower($model->getTag()), self::CLASSIFIED_TAGS, true)) {
            return null;
        }

        $key = self::catalogKey($model);
        $override = $this->rules->overrideFor($key.':'.strtolower($model->getTag()), $key);
        if (null !== $override) {
            return $override;
        }

        $price = $model->getPriceOut();
        if ($price <= 0.0 || !$model->isPriceKnown() || self::PER_MILLION_TOKENS !== strtolower($model->getOutUnit())) {
            return ModelClass::Regular;
        }
        if ($price >= $this->rules->frontierMinOutUsd()) {
            return ModelClass::Frontier;
        }

        return $price <= $this->rules->basicMaxOutUsd() ? ModelClass::Basic : ModelClass::Regular;
    }

    /**
     * Whether the seat of this account reaches the model.
     *
     * @param string|null $capability what the model is asked for, e.g. `CHAT`; null when the caller does not say
     */
    public function allows(User $user, Model $model, ?string $capability = null): bool
    {
        return !$this->rules->active() || $this->levelAllows($user->getRateLimitLevel(), $model, $capability);
    }

    /**
     * {@see allows()} for an account id. A caller without an account, or
     * with an id that names none, has no seat and is not limited here.
     */
    public function allowsAccount(?int $userId, Model $model, ?string $capability = null): bool
    {
        $level = $this->seatOf($userId);

        return null === $level || $this->levelAllows($level, $model, $capability);
    }

    /**
     * Whether the seat of the account reaches a model the catalog has no
     * row for, such as the model a provider picks by itself. Without a
     * row there is no price, and a model without a price is regular.
     */
    public function allowsUnlisted(?int $userId): bool
    {
        $level = $this->limitedSeatOf($userId);

        return null === $level || in_array(ModelClass::Regular, $this->rules->classesOf($level) ?? [], true);
    }

    /**
     * The level of the account while the rule acts, or null when it does
     * not act or the id names no account.
     */
    public function seatOf(?int $userId): ?string
    {
        if (null === $userId || $userId <= 0 || !$this->rules->active()) {
            return null;
        }
        $user = $this->users->find($userId);

        return $user instanceof User ? $user->getRateLimitLevel() : null;
    }

    /**
     * The level of the account when the rule limits that level to some
     * classes, else null. The callers that walk a list of models ask this
     * first, so an account without a limit costs no lookup per model.
     */
    public function limitedSeatOf(?int $userId): ?string
    {
        $level = $this->seatOf($userId);

        return null !== $level && null !== $this->rules->classesOf($level) ? $level : null;
    }

    /**
     * The classes a level may use, cheapest first, for the plans answer.
     * Null while the rule does not act: then a plan says nothing about
     * models. A level the setting does not name reaches every class.
     *
     * @return list<ModelClass>|null
     */
    public function classesFor(string $level): ?array
    {
        if (!$this->rules->active()) {
            return null;
        }

        return $this->rules->classesOf($level) ?? ModelClass::cases();
    }

    /**
     * The name of the lowest plan this installation sells whose level
     * reaches the model, for the sentence a refused caller reads. Null
     * when it sells no such plan.
     */
    public function availableOn(Model $model, ?string $capability = null): ?string
    {
        foreach (AccountLevel::SELLABLE as $level) {
            if ($this->levelAllows($level, $model, $capability) && $this->plans->isPurchasable($level)) {
                return AccountLevel::displayName($level);
            }
        }

        return null;
    }

    /**
     * Whether a level reaches the model, without asking whether the rule
     * acts. A row without a class is reached for what it is, and not for
     * a step that asks for a chat or a vision model.
     */
    private function levelAllows(string $level, Model $model, ?string $capability = null): bool
    {
        $allowed = $this->rules->classesOf($level);
        if (null === $allowed) {
            return true;
        }
        $class = $this->classOf($model);
        if (null === $class) {
            return !self::asksForAClass($capability);
        }

        return in_array($class, $allowed, true);
    }

    /** Whether a capability is served by the models that have a class: chat models and vision models. */
    private static function asksForAClass(?string $capability): bool
    {
        $tag = ModelCatalog::CAPABILITY_TAGS[strtoupper((string) $capability)] ?? null;

        return null !== $tag && in_array($tag, self::CLASSIFIED_TAGS, true);
    }

    /**
     * The catalog key of a row without its tag, `service:providerid`, in
     * the form {@see SeatModelRules::normalKey()} gives a key of the
     * settings: lower case, with a colon inside the provider id written
     * as a dash.
     */
    private static function catalogKey(Model $model): string
    {
        return strtolower($model->getService()).':'.strtolower(str_replace(':', '-', $model->getProviderId()));
    }
}
