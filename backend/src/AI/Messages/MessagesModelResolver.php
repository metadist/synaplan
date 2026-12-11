<?php

declare(strict_types=1);

namespace App\AI\Messages;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotAllowedException;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use Psr\Log\LoggerInterface;

/**
 * Resolves a Claude Code / Anthropic model id against BMODELS.
 *
 * Order: exact providerId → exact name → MODEL_ALIASES map → strip trailing
 * `-YYYYMMDD` and retry providerId/name → fail closed (null). Only active
 * chat rows match: an embedding or image row with the same id is never run
 * as a chat model, and a vision twin is not billed for a chat turn.
 *
 * Unknown models must NOT pass through: CostCalculationService returns zero
 * cost for a null model_id, which would silently disable budget enforcement.
 *
 * @phpstan-type ResolvedModel array{
 *     provider: string,
 *     providerModelId: string,
 *     displayModel: string,
 *     model_id: int,
 *     requested: string,
 *     aliased_from: string|null
 * }
 */
final readonly class MessagesModelResolver
{
    private const CHAT_TAG = 'chat';
    private const MAX_SUGGESTIONS = 20;
    private const DEFAULT_CAPABILITY = 'CHAT';

    public function __construct(
        private ModelRepository $modelRepository,
        private MessagesGatewayConfig $config,
        private LoggerInterface $logger,
        private ModelAllowListGuard $allowList,
    ) {
    }

    /**
     * @return ResolvedModel|null
     */
    public function resolve(?string $modelString): ?array
    {
        if (null === $modelString || '' === trim($modelString)) {
            return null;
        }

        $requested = trim($modelString);
        $aliasedFrom = null;
        $candidate = $requested;

        $fromCatalog = $this->findByCatalogKey($requested);
        if (null !== $fromCatalog) {
            return $this->toResolved($fromCatalog, $requested, null);
        }

        $aliases = $this->config->modelAliases();
        if (isset($aliases[$candidate])) {
            $aliasedFrom = $candidate;
            $candidate = $aliases[$candidate];
        } else {
            foreach ($aliases as $pattern => $target) {
                if ($this->matchesAliasPattern($pattern, $candidate)) {
                    $aliasedFrom = $candidate;
                    $candidate = $target;
                    break;
                }
            }
        }

        $model = $this->findActiveModel($candidate);
        if (null === $model) {
            $normalized = $this->stripDatedSuffix($candidate);
            if (null !== $normalized && $normalized !== $candidate) {
                $model = $this->findActiveModel($normalized);
                if (null !== $model) {
                    $candidate = $normalized;
                }
            }
        }

        if (null === $model) {
            $this->logger->info('MessagesGateway: model not resolved', [
                'requested' => $requested,
                'candidate' => $candidate,
                'aliased_from' => $aliasedFrom,
            ]);

            return null;
        }

        return $this->toResolved($model, $requested, $aliasedFrom);
    }

    /**
     * Whether the caller's seat or group allow-list leaves out a model the
     * request named. The caller's configured CHAT default is never left
     * out: an admin may lock a default outside the list.
     *
     * @param ResolvedModel $resolved
     */
    public function isOutsideAllowList(int $userId, array $resolved): bool
    {
        return !$this->allowList->isAllowed($userId, $resolved['model_id'], self::DEFAULT_CAPABILITY);
    }

    /**
     * The sentence for a model {@see isOutsideAllowList()} refused: that the
     * caller's plan does not include it and which plan does, or that the
     * group allow-list does not hold it.
     *
     * @param ResolvedModel $resolved
     */
    public function refusalMessage(int $userId, array $resolved): string
    {
        $model = $this->modelRepository->find($resolved['model_id']);
        try {
            if ($model instanceof Model) {
                $this->allowList->assertAllowed($userId, $model, $resolved['requested'], self::DEFAULT_CAPABILITY);
            }
        } catch (ModelNotAllowedException $e) {
            return $e->getMessage();
        }

        return (new ModelNotAllowedException($resolved['requested']))->getMessage();
    }

    /**
     * Use this BMODELS row as-is. A second lookup by provider id is unsafe:
     * chat and pic2text rows can share one provider id.
     *
     * @return ResolvedModel
     */
    public function resolveSelected(Model $model): array
    {
        $requested = $model->getProviderId();
        if ('' === $requested) {
            $requested = $model->getName();
        }

        return $this->toResolved($model, $requested, null);
    }

    /**
     * @return ResolvedModel
     */
    private function toResolved(Model $model, string $requested, ?string $aliasedFrom): array
    {
        return [
            'provider' => strtolower($model->getService()),
            'providerModelId' => $model->getProviderId() ?: $model->getName(),
            'displayModel' => $model->getProviderId() ?: $model->getName(),
            'model_id' => (int) $model->getId(),
            'requested' => $requested,
            'aliased_from' => $aliasedFrom,
        ];
    }

    private function findByCatalogKey(string $key): ?Model
    {
        if (!str_contains($key, ':')) {
            return null;
        }

        $bid = $this->modelRepository->findIdByCatalogKey($key);
        if (null === $bid) {
            return null;
        }

        $model = $this->modelRepository->find($bid);
        if (!$model instanceof Model || 1 !== $model->getActive() || self::CHAT_TAG !== strtolower($model->getTag())) {
            return null;
        }

        return $model;
    }

    /**
     * Active Anthropic chat model ids this caller's allow-list accepts, for
     * 404 messages. A model the caller may not use is never suggested.
     *
     * @return list<string>
     */
    public function listResolvableAnthropicModelIds(int $userId): array
    {
        $anthropic = array_values(array_filter(
            $this->modelRepository->findActiveByTag(self::CHAT_TAG),
            static fn (Model $model): bool => 'anthropic' === strtolower($model->getService()),
        ));

        $ids = [];
        foreach ($this->allowList->filterAllowed($userId, $anthropic) as $model) {
            $id = $model->getProviderId() ?: $model->getName();
            if ('' !== $id) {
                $ids[] = $id;
            }
        }
        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * The 404 text for a model that did not resolve, with the ids this
     * caller could use instead.
     */
    public function notFoundMessage(?string $requested, int $userId): string
    {
        $suggestions = $this->listResolvableAnthropicModelIds($userId);
        $hint = [] === $suggestions
            ? 'No active Anthropic models are configured.'
            : 'Resolvable Anthropic models: '.implode(', ', array_slice($suggestions, 0, self::MAX_SUGGESTIONS));

        return sprintf(
            'The model `%s` does not exist or is not available on this Synaplan instance. %s',
            $requested ?? '(none)',
            $hint,
        );
    }

    private function findActiveModel(string $idOrName): ?Model
    {
        $byProviderId = $this->modelRepository->createQueryBuilder('m')
            ->where('m.providerId = :pid')
            ->andWhere('m.active = 1')
            ->andWhere('LOWER(m.tag) = :tag')
            ->setParameter('pid', $idOrName)
            ->setParameter('tag', self::CHAT_TAG)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if ($byProviderId instanceof Model) {
            return $byProviderId;
        }

        $byName = $this->modelRepository->createQueryBuilder('m')
            ->where('m.name = :name')
            ->andWhere('m.active = 1')
            ->andWhere('LOWER(m.tag) = :tag')
            ->setParameter('name', $idOrName)
            ->setParameter('tag', self::CHAT_TAG)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $byName instanceof Model ? $byName : null;
    }

    private function stripDatedSuffix(string $id): ?string
    {
        if (1 === preg_match('/^(.*)-\d{8}$/', $id, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Supports trailing `*` wildcards in alias keys (e.g. `claude-sonnet-4-*`).
     */
    private function matchesAliasPattern(string $pattern, string $candidate): bool
    {
        if (!str_contains($pattern, '*')) {
            return false;
        }

        $regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/i';

        return 1 === preg_match($regex, $candidate);
    }
}
