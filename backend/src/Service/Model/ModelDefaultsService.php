<?php

declare(strict_types=1);

namespace App\Service\Model;

use App\Entity\Config;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Embedding\Exception\PremiumRequiredException;
use App\Service\Embedding\VectorizeModelChangePolicy;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\Model\Exception\DefaultModelRejectedException;
use App\Service\ModelConfigService;
use App\Service\SelfAware\CapabilityInventory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Default models per capability (DEFAULTMODEL rows), as the AI Models page
 * reads and saves them.
 *
 * Two scopes: a person's own defaults, and the instance defaults (ownerId=0)
 * an admin sets for everyone. What is reported is the model that actually
 * answers — after group allow-lists, locks and the provider-usability
 * fallback — not merely the stored row.
 *
 * Where plans are sold, a level can start on models of its own
 * ({@see \App\Service\Billing\SeatDefaultModel}). The page then names the
 * plan, marks the defaults that come from it, and its reset button takes
 * the person back to them.
 */
final readonly class ModelDefaultsService
{
    private const CONFIG_GROUP = 'DEFAULTMODEL';

    /** The source of a default that is the model the plan of the account starts on. */
    private const SOURCE_PLAN = 'plan';

    /** The sources that go before the model of the plan: the person's own choice and the default of their group. */
    private const SOURCES_BEFORE_THE_PLAN = ['user', 'group'];

    public function __construct(
        private EntityManagerInterface $em,
        private ConfigRepository $configRepository,
        private ModelRepository $modelRepository,
        private ModelConfigService $modelConfigService,
        private IamConfig $iamConfig,
        private VectorizeModelChangePolicy $vectorizePolicy,
        private ?LayeredConfigResolver $layeredConfigResolver = null,
        private ?GroupPolicyService $groupPolicyService = null,
        private ?CapabilityInventory $capabilityInventory = null,
        private ?ModelAllowListGuard $modelGuard = null,
    ) {
    }

    /**
     * The system-wide defaults with the same provider-usability fallback
     * generation applies. Guests run as the ANONYMOUS processing user, which
     * stores no defaults and belongs to no group, so this is exactly what a
     * guest chat uses. With group policies on, a group default still wins for
     * that group's members; this is the layer beneath it.
     *
     * `stored` is the saved row itself, before that fallback, so a caller can
     * put back exactly what was configured.
     *
     * @return array{defaults: array<string, ?int>, locked: array<string, bool>, sources: array<string, ?string>, stored: array<string, ?int>}
     */
    public function instanceDefaults(): array
    {
        $defaults = [];
        $locked = [];
        $sources = [];
        $stored = [];
        foreach (PickerCapabilities::ALL as $capability) {
            $row = $this->storedRow(0, $capability);
            $defaults[$capability] = $this->modelConfigService->getDefaultModel($capability);
            $locked[$capability] = false;
            $sources[$capability] = null !== $row ? 'admin' : null;
            $value = trim((string) $row?->getValue());
            $stored[$capability] = is_numeric($value) ? (int) $value : null;
        }

        return [
            'defaults' => $defaults,
            'locked' => $locked,
            'sources' => $sources,
            'stored' => $stored,
        ];
    }

    /**
     * The defaults the AI Models page shows for a person, per capability.
     *
     * `plan` is the level of the account when it starts on models of its
     * own here ({@see planOf()}), else null. A default that is the model
     * of that level, and that neither the person nor their group chose,
     * has the source `plan`.
     *
     * @return array{defaults: array<string, ?int>, locked: array<string, bool>, sources: array<string, ?string>, plan: array{level: string, name: string}|null}
     */
    public function userDefaults(int $userId): array
    {
        $defaults = [];
        $locked = [];
        $sources = [];
        $package = $this->planOf($userId);
        $groupPolicies = null !== $this->layeredConfigResolver
            && $this->iamConfig->isGroupPoliciesEnabled($userId);

        foreach (PickerCapabilities::ALL as $capability) {
            // VECTORIZE is system-wide (one Qdrant collection, one
            // dimension), so the per-user lookup is skipped and the dropdown
            // can never disagree with what the indexer uses. Group policies
            // are the exception: the indexer then resolves through the
            // allow-list, so the dropdown follows that same model.
            if ('VECTORIZE' === $capability && !$groupPolicies) {
                $config = $this->storedRow(0, 'VECTORIZE');
                $sources[$capability] = null !== $config ? 'admin' : null;
                if ($config) {
                    $modelId = (int) $config->getValue();
                    $model = $this->modelRepository->find($modelId);
                    $defaults[$capability] = ($model && 1 === $model->getActive()) ? $modelId : null;
                } else {
                    $defaults[$capability] = null;
                }
                $locked[$capability] = null !== $this->layeredConfigResolver
                    && $this->layeredConfigResolver->isLocked('DEFAULTMODEL', $capability, $userId);
                continue;
            }

            // The model generation will use: allow-list and locks when group
            // policies are on, and the provider-usability fallback either way.
            // An active row whose provider has no key is not what runs.
            $reported = $this->modelConfigService->reportedDefault($capability, $userId);
            $defaults[$capability] = $reported['id'];
            $locked[$capability] = $reported['locked'];
            $sources[$capability] = $this->isOfThePlan($package, $userId, $capability, $reported) ? self::SOURCE_PLAN : $reported['source'];
        }

        return [
            'defaults' => $defaults,
            'locked' => $locked,
            'sources' => $sources,
            'plan' => null === $package ? null : ['level' => $package, 'name' => AccountLevel::displayName($package)],
        ];
    }

    /**
     * Whether the default that answers is the model the plan of the
     * account starts on, and nobody decided it for the account: no lock,
     * no choice of the person, no default of their group.
     *
     * @param array{id: int|null, source: string|null, locked: bool} $reported
     */
    private function isOfThePlan(?string $package, int $userId, string $capability, array $reported): bool
    {
        return null !== $package
            && null !== $reported['id']
            && !$reported['locked']
            && !in_array($reported['source'], self::SOURCES_BEFORE_THE_PLAN, true)
            && $reported['id'] === $this->planModel($userId, $capability);
    }

    /**
     * The level of the account when its plan gives it a model here: the
     * settings name models for the level, and at least one of them can
     * answer for this account. Where none can (no provider key for any of
     * them, or the group of the person allows none), the account has no
     * plan defaults to go back to and keeps the suggested models.
     */
    private function planOf(int $userId): ?string
    {
        $package = $this->groupPolicyService?->packageOf($userId);
        if (null === $package) {
            return null;
        }
        foreach (PickerCapabilities::ALL as $capability) {
            if (null !== $this->planModel($userId, $capability)) {
                return $package;
            }
        }

        return null;
    }

    /**
     * The id that answers when the model of the plan is asked for a
     * capability: the model the settings name, or its successor. Null when
     * the plan names none, the account may not use it, or it cannot answer.
     */
    private function planModel(int $userId, string $capability): ?int
    {
        $policy = $this->groupPolicyService;
        $named = $policy?->packageModel($userId, $capability);
        if (null === $policy || null === $named || !$policy->isModelAllowed($userId, $named, $capability)) {
            return null;
        }

        return $this->modelConfigService->answeringModel($named, $userId, $capability);
    }

    /**
     * Save per-capability defaults for the person, or for everyone when
     * `$global` is set (the caller has checked the admin role).
     *
     * Every check runs before the first write, so a refused save changes
     * nothing. Unknown capabilities are ignored; a model that is gone or
     * inactive is skipped and reported.
     *
     * @param array<mixed, mixed> $requested capability => model id
     *
     * @return array{message: string, skipped?: array<string, mixed>, defaults?: array<string, ?int>, replaced?: array<string, ?int>}
     *
     * @throws PremiumRequiredException      switching the embedding model needs a paid plan
     * @throws ModelNotInPlanException       the seat of the person does not reach the model
     * @throws DefaultModelRejectedException a group lock or allow-list forbids the model
     */
    public function save(User $user, array $requested, bool $global): array
    {
        $userId = (int) $user->getId();
        $ownerId = $global ? 0 : $userId;

        $vectorizeChanged = $this->vectorizePolicy->isChange($requested);
        if ($vectorizeChanged) {
            $this->vectorizePolicy->assertCanChange($user);
        }

        if (!$global) {
            $this->assertSeatReaches($userId, $requested);
            $this->assertGroupPolicyAllows($userId, $requested, $vectorizeChanged);
        }

        $skipped = $this->write($ownerId, $requested, $vectorizeChanged);

        if ($vectorizeChanged) {
            $this->vectorizePolicy->changed();
        }
        $this->capabilityInventory?->forget($global ? null : $user->getId());

        $result = [
            'message' => $global ? 'Global default models saved successfully' : 'Default models saved successfully',
        ];

        if (!empty($skipped)) {
            $result['skipped'] = $skipped;
            $result['message'] .= ' (some models were skipped because they are no longer available)';
        }

        if (!$global) {
            // The lock and allow-list checks above memoized the pre-save chain.
            $this->layeredConfigResolver?->reset();
            $effective = $this->userDefaults($userId)['defaults'];
            $result['defaults'] = $effective;

            $replaced = $this->replacedDefaults($requested, $effective, $skipped);
            if ([] !== $replaced) {
                $result['replaced'] = $replaced;
            }
        }

        return $result;
    }

    /**
     * Take the person back to the defaults they started on. Other people
     * and the instance defaults are not touched.
     *
     * An account whose plan starts on models of its own gets those: the
     * person's own choices are removed and nothing is written, so the
     * account follows its plan again, also after a change of plan
     * ({@see resetToThePlan()}).
     *
     * Every other account gets the recommended defaults that are usable on
     * this installation, stored as the settings of the person. For an
     * account on a seat the answer names the model each capability will
     * answer with, as {@see save()} does.
     *
     * @return array{message: string, defaults: array<string, int>, plan?: array{level: string, name: string}}
     */
    public function resetToRecommended(int $userId): array
    {
        $package = $this->planOf($userId);
        if (null !== $package) {
            return $this->resetToThePlan($userId, $package);
        }

        $result = $this->modelConfigService->resetUserDefaults($userId);

        return [
            'message' => sprintf(
                'Applied %d recommended default(s) (removed %d previous override(s))',
                $result['written'],
                $result['removed'],
            ),
            'defaults' => $this->asTheSeatGetsThem($userId, $result['defaults']),
        ];
    }

    /**
     * Removes the person's own default models, so each capability is
     * answered by the model of the plan again, or by what comes after it
     * in the order of {@see \App\Service\Billing\SeatDefaultModel} when the
     * plan names none or its model cannot answer. A default of the group
     * of the person still goes before the plan.
     *
     * @return array{message: string, defaults: array<string, int>, plan: array{level: string, name: string}}
     */
    private function resetToThePlan(int $userId, string $package): array
    {
        $own = $this->configRepository->findBy(['ownerId' => $userId, 'group' => self::CONFIG_GROUP]);
        $this->configRepository->removeAll($own);
        // The defaults of the person were read before their rows were removed.
        $this->layeredConfigResolver?->reset();
        $this->capabilityInventory?->forget($userId);

        $name = AccountLevel::displayName($package);

        return [
            'message' => sprintf('Reset to the %s defaults (removed %d own choice(s))', $name, count($own)),
            'defaults' => array_filter($this->userDefaults($userId)['defaults'], static fn (?int $id): bool => null !== $id),
            'plan' => ['level' => $package, 'name' => $name],
        ];
    }

    /**
     * The defaults just stored, as an account on a seat
     * gets them: each capability with the model that answers for it. A
     * capability the seat has no usable model for is left out. Any other
     * account gets the stored defaults back unchanged.
     *
     * @param array<string, int> $stored capability => model id
     *
     * @return array<string, int>
     */
    private function asTheSeatGetsThem(int $userId, array $stored): array
    {
        if (true !== $this->modelGuard?->limitsAccount($userId)) {
            return $stored;
        }

        // The defaults were read before the reset wrote the new ones.
        $this->layeredConfigResolver?->reset();
        $effective = [];
        foreach (array_keys($stored) as $capability) {
            $modelId = $this->modelConfigService->getDefaultModel($capability, $userId);
            if (null !== $modelId) {
                $effective[$capability] = $modelId;
            }
        }

        return $effective;
    }

    /**
     * The seat rule alone, whatever else is switched on: a person does not
     * save a default that their seat does not reach.
     *
     * @param array<mixed, mixed> $requested
     *
     * @throws ModelNotInPlanException
     */
    private function assertSeatReaches(int $userId, array $requested): void
    {
        foreach ($requested as $capability => $modelId) {
            if (is_string($capability) && is_numeric($modelId)) {
                $this->modelGuard?->assertIdInPlan($userId, (int) $modelId, $capability);
            }
        }
    }

    /**
     * @param array<mixed, mixed> $requested
     *
     * @throws DefaultModelRejectedException
     */
    private function assertGroupPolicyAllows(int $userId, array $requested, bool $vectorizeChanged): void
    {
        if (null === $this->layeredConfigResolver || !$this->iamConfig->isGroupPoliciesEnabled($userId)) {
            return;
        }

        foreach ($requested as $capability => $modelId) {
            if (!is_string($capability)) {
                continue;
            }
            if ('VECTORIZE' === $capability && !$vectorizeChanged) {
                continue;
            }
            if ($this->layeredConfigResolver->isLocked('DEFAULTMODEL', $capability, $userId)) {
                throw DefaultModelRejectedException::locked($capability);
            }
            if (is_numeric($modelId)
                && null !== $this->groupPolicyService
                && !$this->groupPolicyService->isModelAllowed($userId, (int) $modelId)
            ) {
                throw DefaultModelRejectedException::notAllowed($capability);
            }
        }
    }

    /**
     * @param array<mixed, mixed> $requested
     *
     * @return array<string, mixed> capability => requested id, for models that are gone or inactive
     */
    private function write(int $ownerId, array $requested, bool $vectorizeChanged): array
    {
        $skipped = [];

        foreach ($requested as $capability => $modelId) {
            if (!is_string($capability) || !in_array($capability, PickerCapabilities::ALL, true)) {
                continue;
            }

            // An unchanged VECTORIZE is not written: no one reads a per-user
            // row for it, and rewriting it would refresh the embedding cache
            // for nothing (#891).
            if ('VECTORIZE' === $capability && !$vectorizeChanged) {
                continue;
            }

            $model = $this->modelRepository->find($modelId);
            if (!$model || 1 !== $model->getActive()) {
                $skipped[$capability] = $modelId;
                continue;
            }

            // Written to $ownerId only. A user-scoped VECTORIZE must never
            // escalate into a global change (PR #853); only `global`, which
            // requires the admin role, writes ownerId=0.
            $config = $this->storedRow($ownerId, $capability);
            if (!$config) {
                $config = new Config();
                $config->setOwnerId($ownerId);
                $config->setGroup('DEFAULTMODEL');
                $config->setSetting($capability);
            }

            $config->setValue((string) $modelId);
            $this->em->persist($config);
        }

        $this->em->flush();

        return $skipped;
    }

    /**
     * Requested capabilities whose saved model is not the one that applies,
     * mapped to the model that applies instead (null when none does).
     *
     * @param array<mixed, mixed>  $requested
     * @param array<string, ?int>  $effective
     * @param array<string, mixed> $skipped
     *
     * @return array<string, ?int>
     */
    private function replacedDefaults(array $requested, array $effective, array $skipped): array
    {
        $replaced = [];
        foreach ($requested as $capability => $modelId) {
            // VECTORIZE always resolves through the global row, so a per-user
            // echo of it is never the applied value and is not a replacement.
            if (!is_string($capability) || 'VECTORIZE' === $capability || !is_numeric($modelId)
                || isset($skipped[$capability]) || !array_key_exists($capability, $effective)
            ) {
                continue;
            }
            $requestedId = (int) $modelId;
            if ($effective[$capability] !== $requestedId) {
                $replaced[$capability] = $effective[$capability];
                continue;
            }
            // getDefaultModel() hands back the saved id when nothing else can
            // serve. That is still a replacement: no model applies.
            if (!$this->modelConfigService->isConfiguredModelUsable($requestedId)) {
                $replaced[$capability] = null;
            }
        }

        return $replaced;
    }

    private function storedRow(int $ownerId, string $capability): ?Config
    {
        return $this->configRepository->findOneBy([
            'ownerId' => $ownerId,
            'group' => 'DEFAULTMODEL',
            'setting' => $capability,
        ]);
    }
}
