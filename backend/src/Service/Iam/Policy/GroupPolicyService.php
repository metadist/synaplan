<?php

declare(strict_types=1);

namespace App\Service\Iam\Policy;

use App\Entity\Config;
use App\Entity\Group;
use App\Entity\Model;
use App\Entity\User;
use App\Model\ModelCatalog;
use App\Repository\ConfigRepository;
use App\Repository\GroupConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Billing\SeatDefaultModel;
use App\Service\Billing\SeatModelPolicy;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\Exception\MissingInstanceDefaultException;

/**
 * Admin read/write for group policy rows and global locks, and the answer
 * to "may this account use this model".
 *
 * That answer comes from two methods, {@see isModelAllowed()} for one model
 * and {@see filterModelsByAllowList()} for a list. Every path that picks a
 * model asks one of them: the chat turn, a default, the picker, the desktop
 * catalog, and the public API through {@see ModelAllowListGuard}. Both ask
 * the seat rule first ({@see SeatModelPolicy}) and then the group
 * allow-list (`MODELS.ALLOWED`), so a rule added to either reaches every
 * path. {@see seatReaches()} is the seat rule alone, for a place that
 * takes a model id from a request or from a stored object of the account.
 * {@see seatLockedRows()} names what the seat leaves out, for the picker;
 * it decides nothing.
 * `Architecture\SeatModelCallersTest` lists the callers of each.
 */
final readonly class GroupPolicyService
{
    public function __construct(
        private LayeredConfigResolver $resolver,
        private GroupConfigRepository $groupConfigRepository,
        private ConfigRepository $configRepository,
        private ModelRepository $modelRepository,
        private AuditLogWriter $auditLogWriter,
        private ?SeatModelPolicy $seatModels = null,
        private ?SeatDefaultModel $seatDefault = null,
    ) {
    }

    /**
     * @return array{settings: array<string, array{value: mixed, source: string|null, locked: bool}>, conflicts: \stdClass}
     */
    public function getGroupConfig(int $groupId, User $actor): array
    {
        $settings = [];
        $conflicts = [];
        foreach (PolicyAllowList::keys() as $key) {
            $parts = PolicyAllowList::split($key);
            if (null === $parts) {
                continue;
            }
            $raw = $this->groupConfigRepository->getValue($groupId, $parts['group'], $parts['setting']);
            $global = $this->configRepository->getValue(0, $parts['group'], $parts['setting']);
            $source = null;
            if (null !== $raw) {
                $source = 'group';
            } elseif (null !== $global) {
                $source = 'admin';
            }
            $settings[$key] = [
                'value' => $this->decodeForApi($parts['group'], $parts['setting'], $raw ?? $global),
                'source' => $source,
                'locked' => $this->resolver->isLocked($parts['group'], $parts['setting'], (int) $actor->getId()),
            ];
            if (str_starts_with($key, 'DEFAULTMODEL.')) {
                $distinct = $this->distinctGroupValues($parts['group'], $parts['setting']);
                if (count($distinct) > 1) {
                    $conflicts[$key] = $distinct;
                }
            }
        }

        // Empty PHP arrays JSON-encode as []. The OpenAPI/Zod contract is an
        // object, and the Users → Policies tab treats a parse miss as a load
        // failure toast.
        return ['settings' => $settings, 'conflicts' => (object) $conflicts];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{settings: array<string, array{value: mixed, source: string|null, locked: bool}>, conflicts: \stdClass}
     */
    public function putGroupConfig(Group $group, array $body, User $actor, string $ip = ''): array
    {
        $groupId = (int) $group->getId();
        foreach ($body as $key => $value) {
            $parts = PolicyAllowList::split($key);
            if (null === $parts) {
                throw new \InvalidArgumentException(sprintf('Unknown policy key "%s".', $key));
            }
            if (null === $value || '' === $value || [] === $value) {
                $this->groupConfigRepository->deleteValue($groupId, $parts['group'], $parts['setting']);
                continue;
            }
            $stored = $this->encodeFromApi($parts['group'], $parts['setting'], $value);
            $this->groupConfigRepository->setValue($groupId, $parts['group'], $parts['setting'], $stored);
        }

        $this->auditLogWriter->record(
            (int) $actor->getId(),
            'policy.set',
            'group',
            (string) $groupId,
            ['keys' => array_keys($body)],
            $ip,
        );

        return $this->getGroupConfig($groupId, $actor);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, bool>
     */
    public function setLocks(array $body, User $actor, string $ip = ''): array
    {
        /** @var list<array{key: string, blocked: bool, row: ?Config}> $planned */
        $planned = [];
        foreach ($body as $key => $on) {
            $parts = PolicyAllowList::split($key);
            if (null === $parts) {
                throw new \InvalidArgumentException(sprintf('Unknown policy key "%s".', $key));
            }
            $blocked = filter_var($on, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
            if (null === $blocked) {
                $blocked = (bool) $on;
            }
            $row = $this->configRepository->findByOwnerGroupAndSetting(0, $parts['group'], $parts['setting']);
            if ($blocked && !$this->hasLockableInstanceDefault($row, $parts['group'], $parts['setting'])) {
                throw new MissingInstanceDefaultException($key);
            }
            $planned[] = ['key' => $key, 'blocked' => $blocked, 'row' => $row];
        }

        $locked = [];
        foreach ($planned as $item) {
            $row = $item['row'];
            if (null === $row) {
                $locked[$item['key']] = false;
                continue;
            }
            $row->setBlocked($item['blocked']);
            $this->configRepository->save($row);
            $locked[$item['key']] = $item['blocked'];
        }

        $this->auditLogWriter->record(
            (int) $actor->getId(),
            'policy.lock',
            'config',
            'locks',
            ['locks' => $locked],
            $ip,
        );

        return $locked;
    }

    private function hasLockableInstanceDefault(?Config $row, string $group, string $setting): bool
    {
        if (!$row instanceof Config) {
            return false;
        }
        // Empty MODELS.ALLOWED is a valid "every model" value.
        if ('MODELS' === $group && 'ALLOWED' === $setting) {
            return true;
        }

        return '' !== trim($row->getValue());
    }

    /**
     * @return array<string, bool>
     */
    public function listLocks(?int $userId): array
    {
        $out = [];
        foreach (PolicyAllowList::keys() as $key) {
            $parts = PolicyAllowList::split($key);
            if (null === $parts) {
                continue;
            }
            $out[$key] = $this->resolver->isLocked($parts['group'], $parts['setting'], $userId);
        }

        return $out;
    }

    /**
     * The rows this account may use, in their given order: first without
     * the rows its seat does not reach, then without the rows its group
     * allow-list leaves out.
     *
     * @param list<array<string, mixed>> $models
     * @param string|null                $capability what the rows are listed for, e.g. `CHAT`; the seat
     *                                               rule needs it for a row without a class
     *
     * @return list<array<string, mixed>>
     */
    public function filterModelsByAllowList(?int $userId, array $models, ?string $capability = null): array
    {
        return $this->withinAllowList($userId, $this->withoutSeatRefused($userId, $models, $capability));
    }

    /**
     * The rows the seat of the account does not reach and its group
     * allow-list holds, each with the plan that would open it, so the
     * picker can name what moving up would open.
     *
     * The plan named is the lowest of the plans the caller can buy that
     * reaches the row, and the row is `purchasable`. When none of those
     * reaches it, the row names the lowest plan on sale that does and is
     * not purchasable: the caller can read where the model is, and buy it
     * elsewhere. A row that neither reaches is left out, and so is a row
     * the allow-list leaves out: moving up opens neither. Empty while the
     * seat rule does not limit the account.
     *
     * @param list<array<string, mixed>>      $models     the rows of one picker, before any filter
     * @param string|null                     $capability what the rows are listed for, e.g. `CHAT`
     * @param (\Closure(): list<string>)|null $plansToBuy the levels the caller can buy, lowest first, read once when a row is locked; null: the plans on sale
     *
     * @return list<array{row: array<string, mixed>, availableOn: string, purchasable: bool}>
     */
    public function seatLockedRows(?int $userId, array $models, ?string $capability = null, ?\Closure $plansToBuy = null): array
    {
        if (null === $this->seatModels || null === $this->seatModels->limitedSeatOf($userId)) {
            return [];
        }

        $locked = [];
        // Read once for the whole list, and only when a row is locked.
        $levelsOnSale = null;
        $levelsToBuy = null;
        foreach ($this->withinAllowList($userId, $models) as $row) {
            $model = isset($row['id']) ? $this->modelRepository->find((int) $row['id']) : null;
            if (!$model instanceof Model || $this->seatModels->allowsAccount($userId, $model, $capability)) {
                continue;
            }
            $levelsToBuy ??= null === $plansToBuy ? $this->seatModels->levelsOnSale() : $plansToBuy();
            $toBuy = $this->seatModels->availableOnAmong($model, $levelsToBuy, $capability);
            if (null !== $toBuy) {
                $locked[] = ['row' => $row, 'availableOn' => $toBuy, 'purchasable' => true];
                continue;
            }
            if (null === $plansToBuy) {
                // The caller buys the plans on sale: none of them opens the row.
                continue;
            }
            $levelsOnSale ??= $this->seatModels->levelsOnSale();
            $plan = $this->seatModels->availableOnAmong($model, $levelsOnSale, $capability);
            if (null !== $plan) {
                $locked[] = ['row' => $row, 'availableOn' => $plan, 'purchasable' => false];
            }
        }

        return $locked;
    }

    /**
     * The rows the group allow-list of the account holds, in their given
     * order. The seat rule is not asked here.
     *
     * @param list<array<string, mixed>> $models
     *
     * @return list<array<string, mixed>>
     */
    private function withinAllowList(?int $userId, array $models): array
    {
        $allowed = $this->resolver->allowedCatalogKeys($userId);
        $scope = $this->allowScope($allowed);
        if ($scope['open']) {
            return $models;
        }
        $allowedSet = $this->allowedSet($allowed);
        $kept = [];
        foreach ($models as $model) {
            $tag = strtolower((string) ($model['tag'] ?? ''));
            if (!$this->tagIsRestricted($scope, $tag)) {
                $kept[] = $model;
                continue;
            }
            if ($this->modelRowMatchesAllowList($model, $allowedSet)) {
                $kept[] = $model;
            }
        }

        return $kept;
    }

    /**
     * The rows without those the seat of the account does not reach. A
     * row without an id, or whose id names no model, is kept: the seat
     * rule knows a model by its catalog row.
     *
     * @param list<array<string, mixed>> $models
     *
     * @return list<array<string, mixed>>
     */
    private function withoutSeatRefused(?int $userId, array $models, ?string $capability): array
    {
        if (null === $this->seatModels?->limitedSeatOf($userId)) {
            return $models;
        }

        return array_values(array_filter(
            $models,
            fn (array $model): bool => !$this->seatRefuses($userId, isset($model['id']) ? (int) $model['id'] : 0, $capability),
        ));
    }

    /** Whether the seat of the account does not reach this model. False while the seat rule does not act. */
    private function seatRefuses(?int $userId, int $modelId, ?string $capability = null): bool
    {
        if (null === $this->seatModels || $modelId <= 0 || null === $this->seatModels->limitedSeatOf($userId)) {
            return false;
        }
        $model = $this->modelRepository->find($modelId);

        return $model instanceof Model && !$this->seatModels->allowsAccount($userId, $model, $capability);
    }

    /**
     * The seat rule alone: whether the seat of the account reaches this
     * model. True whenever the rule does not act, and then it costs no
     * lookup. A place that takes a model id from a request or from a
     * stored object of the account, and does not go through
     * {@see isModelAllowed()}, asks this before it uses the model.
     *
     * @param string|null $capability what the model is asked for, e.g. `CHAT`
     */
    public function seatReaches(?int $userId, int $modelId, ?string $capability = null): bool
    {
        return !$this->seatRefuses($userId, $modelId, $capability);
    }

    /**
     * True when this capability's rows are limited by the allow-list.
     *
     * @param list<array<string, mixed>> $models
     */
    public function rowsAreRestricted(?int $userId, array $models): bool
    {
        $scope = $this->allowScope($this->resolver->allowedCatalogKeys($userId));
        if ($scope['open'] || [] === $models) {
            return false;
        }
        foreach ($models as $model) {
            $tag = strtolower((string) ($model['tag'] ?? ''));
            if ($this->tagIsRestricted($scope, $tag)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this account may use this model: its seat reaches it and its
     * group allow-list holds it.
     *
     * @param bool $lockedDefault the model is a default an admin locked. The allow-list does not
     *                            apply to it (#2103); the seat rule still does
     */
    public function isModelAllowed(?int $userId, int $modelId, ?string $capability = null, bool $lockedDefault = false): bool
    {
        if ($this->seatRefuses($userId, $modelId, $capability)) {
            return false;
        }

        return $lockedDefault || $this->modelMatchesAllowList($modelId, $this->resolver->allowedCatalogKeys($userId));
    }

    /**
     * The model the level of the account starts on for a capability, or
     * null when the level has nothing to say and the configured default
     * applies. {@see SeatDefaultModel} holds the order; this hands it the
     * answer to "is it allowed" so the seat rule and the allow-list are
     * asked here and nowhere else.
     *
     * @param \Closure(int): ?int $serving the id that answers for a model id right now, or null when none can
     */
    public function seatDefaultModel(?int $userId, string $capability, \Closure $serving): ?int
    {
        return $this->seatDefault?->pick(
            $userId,
            $capability,
            fn (int $modelId, bool $lockedDefault): bool => $this->isModelAllowed($userId, $modelId, $capability, $lockedDefault),
            $serving,
        );
    }

    /**
     * The model of the level of the account when it is the configured
     * default of the capability ({@see SeatDefaultModel::configured()}),
     * else null.
     *
     * @param \Closure(int): ?int $serving the id that answers for a model id right now, or null when none can
     */
    public function seatConfiguredModel(?int $userId, string $capability, \Closure $serving): ?int
    {
        return $this->seatDefault?->configured(
            $userId,
            $capability,
            fn (int $modelId, bool $lockedDefault): bool => $this->isModelAllowed($userId, $modelId, $capability, $lockedDefault),
            $serving,
        );
    }

    /** The level of the account when the settings name starting models for it here ({@see SeatDefaultModel::packageOf()}), else null. */
    public function packageOf(?int $userId): ?string
    {
        return $this->seatDefault?->packageOf($userId);
    }

    /** The id of the model that level starts on for a capability ({@see SeatDefaultModel::packageModel()}), or null. */
    public function packageModel(?int $userId, string $capability): ?int
    {
        return $this->seatDefault?->packageModel($userId, $capability);
    }

    /**
     * Whether this group's own allow-list accepts the model.
     *
     * An empty list is not a restriction. Used when a group default is moved
     * onto a replacement: the group's members would otherwise fall through
     * the saved row to a different model.
     */
    public function isModelAllowedForGroup(int $groupId, int $modelId): bool
    {
        $instance = $this->configRepository->findByOwnerGroupAndSetting(0, 'MODELS', 'ALLOWED');
        $raw = $instance instanceof Config && $instance->isBlocked()
            ? $instance->getValue()
            : $this->groupConfigRepository->getValue($groupId, 'MODELS', 'ALLOWED');
        if (null === $raw || '' === trim($raw)) {
            return true;
        }

        return $this->modelMatchesAllowList($modelId, PolicyAllowList::decodeList($raw));
    }

    /**
     * @param list<string> $allowed
     */
    private function modelMatchesAllowList(int $modelId, array $allowed): bool
    {
        $scope = $this->allowScope($allowed);
        if ($scope['open']) {
            return true;
        }
        $model = $this->modelRepository->find($modelId);
        if (!$model instanceof Model) {
            return false;
        }
        // The allow-list stores the model's real tag (VISION, TTS, …), not the
        // capability bucket that groups those aliases in the picker.
        $tag = strtolower($model->getTag());
        if (!$this->tagIsRestricted($scope, $tag)) {
            return true;
        }
        $catalogKey = ModelCatalog::keyOf($model->getService(), $model->getProviderId(), $model->getTag());
        $shortKey = ModelCatalog::shortKeyOf($model->getService(), $model->getProviderId());
        foreach ($allowed as $key) {
            $needle = strtolower($key);
            if ($needle === $catalogKey || $needle === $shortKey) {
                return true;
            }
            if ($this->modelRepository->findIdByCatalogKey($key) === $modelId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which stored layer still names this model after a disallowed default was replaced.
     * Null when the id is a synthesized fallback, not a saved binding.
     */
    public function sourceOfStoredModel(int $userId, string $capability, int $modelId): ?string
    {
        $userRaw = $this->configRepository->getValue($userId, 'DEFAULTMODEL', $capability);
        if (null !== $userRaw && $this->modelRepository->findIdByStoredReference($userRaw) === $modelId) {
            return 'user';
        }

        $globalRaw = $this->configRepository->getValue(0, 'DEFAULTMODEL', $capability);
        foreach ($this->resolver->chain($userId, 'DEFAULTMODEL', $capability) as $raw) {
            if ($this->modelRepository->findIdByStoredReference($raw) !== $modelId) {
                continue;
            }
            if (null !== $globalRaw && $globalRaw === $raw) {
                return 'admin';
            }

            return 'group';
        }

        return null;
    }

    /**
     * Tag a catalog key limits, or null when the key has no tag and applies everywhere.
     */
    public static function tagFromCatalogKey(string $key): ?string
    {
        $parts = explode(':', strtolower(trim($key)));
        if (count($parts) < 3) {
            return null;
        }
        $tag = $parts[array_key_last($parts)];

        return '' === $tag ? null : $tag;
    }

    public static function tagForCapability(?string $capability): ?string
    {
        if (null === $capability || '' === $capability) {
            return null;
        }

        return match (strtoupper($capability)) {
            'ANALYZE', 'CHAT', 'GUARD', 'PLAN', 'SORT', 'SUMMARIZE', 'TOOLS' => 'chat',
            'MEM' => 'mem',
            'EMBEDDING', 'SYNAPSE_VECTORIZE', 'VECTORIZE' => 'vectorize',
            'PIC2TEXT' => 'pic2text',
            'PIC2PIC', 'TEXT2PIC' => 'text2pic',
            'IMG2VID', 'TEXT2VID' => 'text2vid',
            'SOUND2TEXT' => 'sound2text',
            'TEXT2SOUND' => 'text2sound',
            'VOICE_LIVE' => 'voice2voice',
            default => strtolower($capability),
        };
    }

    /**
     * @param list<string> $allowed
     *
     * @return array{open: bool, global: bool, tags: array<string, true>}
     */
    private function allowScope(array $allowed): array
    {
        if ([] === $allowed) {
            return ['open' => true, 'global' => false, 'tags' => []];
        }
        $tags = [];
        $global = false;
        foreach ($allowed as $key) {
            $tag = self::tagFromCatalogKey($key);
            if (null === $tag) {
                $global = true;
                continue;
            }
            $tags[$tag] = true;
        }

        return ['open' => false, 'global' => $global, 'tags' => $tags];
    }

    /**
     * @param list<string> $allowed
     *
     * @return array<string, true>
     */
    private function allowedSet(array $allowed): array
    {
        $allowedSet = [];
        foreach ($allowed as $key) {
            $allowedSet[strtolower($key)] = true;
            $bid = $this->modelRepository->findIdByCatalogKey($key);
            if (null !== $bid) {
                $allowedSet['id:'.$bid] = true;
            }
        }

        return $allowedSet;
    }

    /**
     * @param array{open: bool, global: bool, tags: array<string, true>} $scope
     */
    private function tagIsRestricted(array $scope, string $tag): bool
    {
        if ($scope['open'] || '' === $tag) {
            return false;
        }
        if ($scope['global']) {
            return true;
        }

        return isset($scope['tags'][strtolower($tag)]);
    }

    /**
     * @param array<string, mixed> $model
     * @param array<string, true>  $allowedSet
     */
    private function modelRowMatchesAllowList(array $model, array $allowedSet): bool
    {
        $id = isset($model['id']) ? (int) $model['id'] : 0;
        $service = (string) ($model['service'] ?? '');
        $providerId = (string) ($model['providerId'] ?? '');
        $tag = (string) ($model['tag'] ?? '');
        $catalogKey = ModelCatalog::keyOf($service, $providerId, $tag);
        $shortKey = ModelCatalog::shortKeyOf($service, $providerId);

        return isset($allowedSet[$catalogKey]) || isset($allowedSet[$shortKey]) || isset($allowedSet['id:'.$id]);
    }

    public function catalogKeyForModelId(int $modelId): ?string
    {
        $model = $this->modelRepository->find($modelId);
        if (!$model instanceof Model) {
            return null;
        }

        return ModelCatalog::keyOf($model->getService(), $model->getProviderId(), $model->getTag());
    }

    public function validateStoredValue(string $group, string $setting, string $stored): void
    {
        if ('DEFAULTMODEL' === $group) {
            if (null === $this->modelRepository->findIdByStoredReference($stored)) {
                throw new \InvalidArgumentException(sprintf('Invalid catalog key for %s.%s.', $group, $setting));
            }

            return;
        }
        if ('MODELS' === $group && 'ALLOWED' === $setting) {
            foreach (PolicyAllowList::decodeList($stored) as $key) {
                if (null === ModelCatalog::findBidByKey($key) && !$this->liveModelMatches($key)) {
                    throw new \InvalidArgumentException(sprintf('Invalid catalog key "%s".', $key));
                }
            }

            return;
        }
        if ('RATELIMITS' === $group && 'TIER' === $setting) {
            if (!in_array(strtoupper($stored), PolicyAllowList::TIERS, true)) {
                // The sentence names every tier: "A, B, C or D".
                $tiers = PolicyAllowList::TIERS;
                $last = array_pop($tiers);

                throw new \InvalidArgumentException(sprintf('Rate-limit tier must be %s or %s.', implode(', ', $tiers), $last));
            }
        }
    }

    private function liveModelMatches(string $key): bool
    {
        $needle = strtolower($key);
        foreach ($this->modelRepository->findBy(['active' => 1]) as $model) {
            $full = ModelCatalog::keyOf($model->getService(), $model->getProviderId(), $model->getTag());
            $short = ModelCatalog::shortKeyOf($model->getService(), $model->getProviderId());
            if ($needle === $full || $needle === $short) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function distinctGroupValues(string $group, string $setting): array
    {
        $values = [];
        foreach ($this->groupConfigRepository->findByGroupAndSetting($group, $setting) as $row) {
            // PHP casts numeric-looking keys to int ("-10" → -10). Store the
            // string as the map value so json_encode emits quoted catalog ids,
            // which the Policies Zod schema requires (z.array(z.string())).
            $stored = (string) $row->getValue();
            $values[$stored] = $stored;
        }

        return array_values($values);
    }

    private function decodeForApi(string $group, string $setting, ?string $raw): mixed
    {
        if (null === $raw) {
            return null;
        }
        if ('MODELS' === $group && 'ALLOWED' === $setting) {
            return PolicyAllowList::decodeList($raw);
        }
        if (PolicyAllowList::isBoolKey($group, $setting)) {
            return filter_var($raw, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
        }

        return $raw;
    }

    private function encodeFromApi(string $group, string $setting, mixed $value): string
    {
        if ('MODELS' === $group && 'ALLOWED' === $setting) {
            if (is_string($value)) {
                $list = PolicyAllowList::decodeList($value);
            } elseif (is_array($value)) {
                $list = [];
                foreach ($value as $item) {
                    if (is_string($item) && '' !== trim($item)) {
                        $list[] = trim($item);
                    }
                }
            } else {
                throw new \InvalidArgumentException('MODELS.ALLOWED must be a list of catalog keys.');
            }
            $stored = json_encode($list, \JSON_THROW_ON_ERROR);
            $this->validateStoredValue($group, $setting, $stored);

            return $stored;
        }
        if (PolicyAllowList::isBoolKey($group, $setting)) {
            $bool = filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
            if (null === $bool) {
                throw new \InvalidArgumentException(sprintf('%s.%s must be true or false.', $group, $setting));
            }

            return $bool ? '1' : '0';
        }
        if (!is_string($value) && !is_int($value)) {
            throw new \InvalidArgumentException(sprintf('%s.%s has an invalid value.', $group, $setting));
        }
        $stored = is_int($value) ? (string) $value : trim($value);
        $this->validateStoredValue($group, $setting, $stored);

        return $stored;
    }
}
