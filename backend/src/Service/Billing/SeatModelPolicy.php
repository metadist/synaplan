<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Model;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Model\ModelCatalog;
use App\Repository\UserRepository;

/**
 * Which models a seat reaches: the models of every service but the
 * frontier services, and of those the models assigned to the plan or to a
 * cheaper one.
 *
 * The operator names the frontier services
 * ({@see BillingSetting::FRONTIER_SERVICES}) and the lowest plan of each of
 * their models ({@see BillingSetting::PLAN_MODELS}): EDU, CORE, PRO, or no
 * plan. A higher plan reaches every model of the plans below it. A model of
 * a frontier service that is not assigned is for PRO only. The seats are
 * EDU, CORE and PRO ({@see AccountLevel::SEATS}); every other level reaches
 * every model.
 *
 * Only chat models and the vision models that read a picture have a plan.
 * Media, speech, embedding and internal tool models are limited by the
 * usage budget, never by this rule.
 *
 * A row without a plan does not stand in for one that has a plan. A step
 * that asks for a chat or a vision model (the chat turn, sorting, analysis,
 * reading a picture, and the other capabilities that
 * {@see ModelCatalog::CAPABILITY_TAGS} maps to those two tags) runs on a
 * row tagged `chat` or `pic2text` for a seat. Any other row named for such
 * a step is refused, so naming the memory row of a model does not reach
 * past the plan of its chat row.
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
    /** The tags that have a plan: chat models and the vision models that read a picture. */
    private const PLANNED_TAGS = ['chat', 'pic2text'];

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
     * The lowest plan that reaches the model: `EDU`, `CORE`, `PRO`, or
     * {@see SeatModelRules::NOT_OFFERED}. Null when every plan reaches it:
     * a model of a service that is not a frontier service, or a row of a
     * tag the rule leaves alone.
     */
    public function planOf(Model $model): ?string
    {
        if (!in_array(strtolower($model->getTag()), self::PLANNED_TAGS, true)) {
            return null;
        }

        return $this->rules->planOf($model->getService(), $model->getProviderId());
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
     * row for, such as the model a provider picks by itself. Its plan is
     * the one the setting names for it; a model of a frontier service that
     * it does not name is for PRO only, and a model of any other service is
     * open to every plan.
     *
     * @param string $service    the service that would answer, in any case
     * @param string $providerId the model id the service knows it by
     */
    public function allowsUnlisted(?int $userId, string $service, string $providerId): bool
    {
        $level = $this->limitedSeatOf($userId);

        return null === $level || self::planReaches($level, $this->rules->planOf($service, $providerId));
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
     * The level of the account on an installation that bills, whether the
     * rule limits its seats or not. Null without billing and for an id
     * that names no account. {@see SeatDefaultModel} asks this: a level
     * starts on its own models wherever plans are sold.
     */
    public function billedLevelOf(?int $userId): ?string
    {
        if (null === $userId || $userId <= 0 || !$this->rules->defaultsAct()) {
            return null;
        }
        $user = $this->users->find($userId);

        return $user instanceof User ? $user->getRateLimitLevel() : null;
    }

    /**
     * The level of the account when the rule limits that level, else null.
     * The callers that walk a list of models ask this first, so an account
     * without a limit costs no lookup per model.
     */
    public function limitedSeatOf(?int $userId): ?string
    {
        $level = $this->seatOf($userId);

        return null !== $level && self::limitsLevel($level) ? $level : null;
    }

    /** Whether the rule limits a level: the seats do, every other level reaches every model. */
    public static function limitsLevel(string $level): bool
    {
        return in_array(strtoupper($level), AccountLevel::SEATS, true);
    }

    /**
     * Whether a level reaches a model, for the list of models a plan
     * includes. It does not ask whether the rule acts: the caller does,
     * through {@see isActive()}.
     */
    public function levelReaches(string $level, Model $model): bool
    {
        return $this->levelAllows($level, $model);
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
     * The levels this installation sells, cheapest first. A caller that
     * names the plan of many models reads them once and hands them to
     * {@see availableOnAmong()}: whether a plan is for sale is a query.
     *
     * @return list<string>
     */
    public function levelsOnSale(): array
    {
        return array_values(array_filter(
            AccountLevel::SELLABLE,
            fn (string $level): bool => $this->plans->isPurchasable($level),
        ));
    }

    /**
     * {@see availableOn()} over levels the caller read once with
     * {@see levelsOnSale()}.
     *
     * @param list<string> $levelsOnSale
     */
    public function availableOnAmong(Model $model, array $levelsOnSale, ?string $capability = null): ?string
    {
        foreach ($levelsOnSale as $level) {
            if ($this->levelAllows($level, $model, $capability)) {
                return AccountLevel::displayName($level);
            }
        }

        return null;
    }

    /**
     * Whether a level reaches the model, without asking whether the rule
     * acts. A row without a plan is reached for what it is, and not for a
     * step that asks for a chat or a vision model.
     */
    private function levelAllows(string $level, Model $model, ?string $capability = null): bool
    {
        if (!self::limitsLevel($level)) {
            return true;
        }
        if (!in_array(strtolower($model->getTag()), self::PLANNED_TAGS, true)) {
            return !self::asksForAPlan($capability);
        }

        return self::planReaches($level, $this->planOf($model));
    }

    /**
     * Whether a seat reaches a model of the given plan: null is every
     * plan, no plan reaches a model that is not offered, and a seat
     * reaches its own plan and the cheaper ones.
     */
    private static function planReaches(string $level, ?string $plan): bool
    {
        if (null === $plan) {
            return true;
        }
        $seat = array_search(strtoupper($level), AccountLevel::SEATS, true);
        $needed = array_search($plan, AccountLevel::SEATS, true);

        return false !== $seat && false !== $needed && $seat >= $needed;
    }

    /** Whether a capability is served by the models that have a plan: chat models and vision models. */
    private static function asksForAPlan(?string $capability): bool
    {
        $tag = ModelCatalog::CAPABILITY_TAGS[strtoupper((string) $capability)] ?? null;

        return null !== $tag && in_array($tag, self::PLANNED_TAGS, true);
    }
}
