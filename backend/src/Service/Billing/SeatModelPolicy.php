<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Model;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Model\ModelClass;
use App\Repository\UserRepository;

/**
 * Which models a seat reaches: EDU the basic class, CORE basic and
 * regular, every other level everything.
 *
 * A chat or vision model has a class by what its output costs
 * ({@see classOf()}); the level of the account names the classes it may use
 * ({@see BillingSetting::SEAT_MODEL_CLASSES}). Media, speech, embedding
 * and internal tool models have no class. They are limited by the usage
 * budget, never by this rule.
 *
 * The rule acts only on an installation that bills through Stripe and has
 * `BILLING/SEAT_MODEL_RULES` on. Everywhere else every method here allows
 * everything, so a self-hosted installation is unchanged.
 *
 * Nothing calls this at the place where a model is picked. The two methods
 * of {@see \App\Service\Iam\Policy\GroupPolicyService} that answer "may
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

    /** Whether the seat of this account reaches the model. */
    public function allows(User $user, Model $model): bool
    {
        return !$this->rules->active() || $this->levelAllows($user->getRateLimitLevel(), $model);
    }

    /**
     * {@see allows()} for an account id. A caller without an account, or
     * with an id that names none, has no seat and is not limited here.
     */
    public function allowsAccount(?int $userId, Model $model): bool
    {
        $level = $this->seatOf($userId);

        return null === $level || $this->levelAllows($level, $model);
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
    public function availableOn(Model $model): ?string
    {
        foreach (AccountLevel::SELLABLE as $level) {
            if ($this->levelAllows($level, $model) && $this->plans->isPurchasable($level)) {
                return AccountLevel::displayName($level);
            }
        }

        return null;
    }

    /** Whether a level reaches the model, without asking whether the rule acts. */
    private function levelAllows(string $level, Model $model): bool
    {
        $allowed = $this->rules->classesOf($level);
        if (null === $allowed) {
            return true;
        }
        $class = $this->classOf($model);

        return null === $class || in_array($class, $allowed, true);
    }

    /**
     * The catalog key of a row without its tag, `service:providerid`, in
     * the form the group allow-list uses: lower case, with a colon inside
     * the provider id written as a dash.
     */
    private static function catalogKey(Model $model): string
    {
        return strtolower($model->getService()).':'.strtolower(str_replace(':', '-', $model->getProviderId()));
    }
}
