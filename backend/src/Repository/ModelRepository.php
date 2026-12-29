<?php

namespace App\Repository;

use App\Entity\Model;
use App\Model\ModelCatalog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @extends ServiceEntityRepository<Model>
 */
class ModelRepository extends ServiceEntityRepository implements ResetInterface
{
    /** @var array<string, int> catalog key => id, for the current request */
    private array $idsByCatalogKey = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Model::class);
    }

    /**
     * The id of this install's row for a catalog key (`service:providerId:tag`,
     * or `service:providerId` when that names one model).
     *
     * The key is the model's identity and BMODELS.BCATALOGKEY holds it; the
     * id differs between installs ({@see ModelCatalog::localIdByKey()}).
     * Every service that turns a key into a row goes through here, never
     * through the catalog's own number.
     *
     * Null when the key does not name exactly one catalog model, or when this
     * install holds no row for it.
     */
    public function findIdByCatalogKey(string $key): ?int
    {
        $key = strtolower(trim($key));
        if (isset($this->idsByCatalogKey[$key])) {
            return $this->idsByCatalogKey[$key];
        }

        $id = ModelCatalog::localIdByKey($this->getEntityManager()->getConnection(), $key);
        if (null !== $id) {
            $this->idsByCatalogKey[$key] = $id;
        }

        return $id;
    }

    /**
     * The model id a stored setting names. A model setting (a DEFAULTMODEL
     * row, an environment pin) holds either a BID or a catalog key, and this
     * is the one place that reads it. Null for an empty value, for 0, and for
     * a key that names no model here.
     *
     * Negative ids are the mock models of the dev and test stacks
     * ({@see \App\Seed\ModelSeeder::TEST_MODELS}) and resolve like any other
     * id. Whether the row exists is the caller's question.
     */
    public function findIdByStoredReference(?string $stored): ?int
    {
        $reference = self::storedReference($stored);

        return is_string($reference) ? $this->findIdByCatalogKey($reference) : $reference;
    }

    /**
     * What a stored model setting holds: a model id, a catalog key, or null
     * for none ({@see findIdByStoredReference()}).
     */
    public static function storedReference(?string $stored): int|string|null
    {
        $stored = trim((string) $stored);
        if (is_numeric($stored)) {
            return 0 !== (int) $stored ? (int) $stored : null;
        }

        return '' === $stored ? null : $stored;
    }

    /**
     * {@see findIdByCatalogKey()} for a map of keys, all or nothing: null when
     * one key does not resolve, because a set of bindings that is only half
     * there is worse than none.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, string> $keys
     *
     * @return array<TKey, int>|null
     */
    public function findIdsByCatalogKeys(array $keys): ?array
    {
        $ids = [];
        foreach ($keys as $name => $key) {
            $id = $this->findIdByCatalogKey($key);
            if (null === $id) {
                return null;
            }
            $ids[$name] = $id;
        }

        return $ids;
    }

    public function reset(): void
    {
        $this->idsByCatalogKey = [];
    }

    /**
     * Get eligible models by tag (capability).
     *
     * @param string     $tag            Model tag (e.g., 'chat', 'pic2text', 'text2pic', 'vectorize')
     * @param bool       $selectableOnly Only selectable models (BSELECTABLE = 1)
     * @param float|null $minRating      Minimum rating filter
     *
     * @return Model[] Array of models sorted by quality DESC, id ASC
     */
    public function findByTag(string $tag, bool $selectableOnly = true, ?float $minRating = null): array
    {
        $qb = $this->createQueryBuilder('m')
            ->where('m.tag = :tag')
            ->setParameter('tag', $tag)
            ->orderBy('m.quality', 'DESC')
            ->addOrderBy('m.id', 'ASC');

        if ($selectableOnly) {
            $qb->andWhere('m.selectable = 1');
        }

        if (null !== $minRating) {
            $qb->andWhere('m.rating > :minRating')
                ->setParameter('minRating', $minRating);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Every row this install currently offers, regardless of capability.
     *
     * Used by the model-availability check, which must judge what the running
     * database serves rather than what the catalog declares — an install can
     * hold active rows the catalog dropped long ago.
     *
     * @return Model[] Array of active models sorted by service, then id
     */
    public function findAllActive(): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.active = 1')
            ->orderBy('m.service', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every BMODELS row on this install, including inactive / unselectable /
     * retired. Used by new-model discovery: a deliberate retirement is a known
     * decision and must not reappear as "pending".
     *
     * @return Model[]
     */
    public function findAllForDiscovery(): array
    {
        return $this->createQueryBuilder('m')
            ->orderBy('m.service', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get model by service and provider ID.
     *
     * @param string $service    Service name (e.g., 'Ollama', 'OpenAI')
     * @param string $providerId Provider-specific model ID
     */
    public function findByServiceAndProviderId(string $service, string $providerId): ?Model
    {
        return $this->createQueryBuilder('m')
            ->where('m.service = :service')
            ->andWhere('m.providerId = :providerId')
            ->setParameter('service', $service)
            ->setParameter('providerId', $providerId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The priced catalog row for a provider call. Service names are stored in
     * mixed case (`Anthropic`) while providers report themselves in lower case.
     * A chat row wins over a vision row that shares the same model id.
     */
    public function findChatIdByProvider(string $providerName, string $modelName): ?int
    {
        /** @var list<Model> $rows */
        $rows = $this->createQueryBuilder('m')
            ->where('LOWER(m.service) = :service')
            ->andWhere('m.providerId = :model')
            ->setParameter('service', strtolower(trim($providerName)))
            ->setParameter('model', $modelName)
            ->getQuery()
            ->getResult();

        $chosen = null;
        foreach ($rows as $row) {
            if ('chat' === $row->getTag()) {
                return (int) $row->getId();
            }
            $chosen ??= $row;
        }

        return null !== $chosen ? (int) $chosen->getId() : null;
    }

    /**
     * Get all available tags/capabilities.
     *
     * @return array Array of tag strings
     */
    public function getAllTags(): array
    {
        $results = $this->createQueryBuilder('m')
            ->select('DISTINCT m.tag')
            ->where('m.selectable = 1')
            ->getQuery()
            ->getScalarResult();

        return array_map(fn ($r) => $r['tag'], $results);
    }

    /**
     * Services behind the chat models a user can actually pick.
     *
     * Deliberately DB-only: this feeds the public runtime config, which must
     * not depend on live provider probes (Ollama's availability check performs
     * an HTTP request, which an unauthenticated endpoint cannot afford).
     *
     * @return string[] Service names as stored, e.g. ['Anthropic', 'OpenAI']
     */
    public function findSelectableChatServices(): array
    {
        $results = $this->createQueryBuilder('m')
            ->select('DISTINCT m.service')
            ->where('m.tag = :tag')
            ->andWhere('m.selectable = 1')
            ->andWhere('m.active = 1')
            ->setParameter('tag', 'chat')
            ->orderBy('m.service', 'ASC')
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): string => (string) $row['service'], $results);
    }

    /**
     * Get all unique provider-capability combinations from DB
     * Returns: ['openai' => ['chat', 'embedding'], 'ollama' => ['chat', 'vectorize'], ...].
     */
    public function getProviderCapabilities(): array
    {
        $qb = $this->createQueryBuilder('m')
            ->select('LOWER(m.service) as provider', 'm.tag as capability')
            ->groupBy('m.service', 'm.tag')
            ->orderBy('m.service', 'ASC')
            ->addOrderBy('m.tag', 'ASC');

        $results = $qb->getQuery()->getResult();

        $capabilities = [];
        foreach ($results as $row) {
            $provider = $row['provider'];
            $capability = $row['capability'];

            if (!isset($capabilities[$provider])) {
                $capabilities[$provider] = [];
            }

            if (!in_array($capability, $capabilities[$provider])) {
                $capabilities[$provider][] = $capability;
            }
        }

        return $capabilities;
    }

    /**
     * Find a model with a specific feature (e.g., 'vision', 'reasoning').
     *
     * @param string $feature    Feature name from model's JSON features array
     * @param string $tag        Model tag/capability (default: 'chat')
     * @param bool   $activeOnly Only return active/selectable models
     *
     * @return Model|null First matching model ordered by quality DESC
     */
    public function findByFeature(string $feature, string $tag = 'chat', bool $activeOnly = true): ?Model
    {
        // Get all models of the tag and filter by feature in PHP
        // This is necessary because Doctrine DQL doesn't support JSON_CONTAINS natively
        $models = $this->findByTag($tag, $activeOnly);

        foreach ($models as $model) {
            if ($model->hasFeature($feature)) {
                return $model;
            }
        }

        return null;
    }

    /**
     * Find all models with a specific feature.
     *
     * @param string $feature    Feature name from model's JSON features array
     * @param string $tag        Model tag/capability (default: 'chat')
     * @param bool   $activeOnly Only return active/selectable models
     *
     * @return Model[] Array of matching models ordered by quality DESC
     */
    public function findAllByFeature(string $feature, string $tag = 'chat', bool $activeOnly = true): array
    {
        // Get all models of the tag and filter by feature in PHP
        // This is necessary because Doctrine DQL doesn't support JSON_CONTAINS natively
        $models = $this->findByTag($tag, $activeOnly);

        return array_filter($models, fn (Model $model): bool => $model->hasFeature($feature));
    }

    /**
     * Resolve the catalog row behind a live provider call.
     *
     * Service names are compared case-insensitively: BSERVICE stores them in
     * CamelCase ('OpenAI', 'Groq') while providers report themselves lowercase
     * from getName(). The tag is part of the lookup because one provider model
     * id can back several rows — Groq's Qwen backs both the chat and the vision
     * entry, and a vision outage must not be charged to the chat row.
     */
    public function findIdByServiceProviderIdAndTag(string $service, string $providerId, string $tag): ?int
    {
        $result = $this->createQueryBuilder('m')
            ->select('m.id')
            ->where('LOWER(m.service) = :service')
            ->andWhere('LOWER(m.providerId) = :providerId')
            ->andWhere('m.tag = :tag')
            ->setParameter('service', mb_strtolower($service))
            ->setParameter('providerId', mb_strtolower($providerId))
            ->setParameter('tag', $tag)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null === $result ? null : (int) $result['id'];
    }

    /**
     * Every model of one service, keyed by the lowercased provider model id.
     *
     * Feeds the catalog diff: one query per provider instead of one per model.
     *
     * @return array<string, list<Model>>
     */
    public function findByServiceIndexedByProviderId(string $service): array
    {
        $models = $this->createQueryBuilder('m')
            ->where('LOWER(m.service) = :service')
            ->setParameter('service', mb_strtolower($service))
            ->getQuery()
            ->getResult();

        $indexed = [];
        foreach ($models as $model) {
            /* @var Model $model */
            $indexed[mb_strtolower($model->getProviderId())][] = $model;
        }

        return $indexed;
    }

    /**
     * All distinct service names present in the catalog, as stored.
     *
     * @return list<string>
     */
    public function findAllServices(): array
    {
        $results = $this->createQueryBuilder('m')
            ->select('DISTINCT m.service')
            ->orderBy('m.service', 'ASC')
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): string => (string) $row['service'], $results);
    }

    /**
     * Active SOUND2TEXT (or other tag) rows an external STT caller may request.
     *
     * @return list<Model>
     */
    public function findActiveByTag(string $tag): array
    {
        /** @var list<Model> $models */
        $models = $this->createQueryBuilder('m')
            ->where('m.tag = :tag')
            ->andWhere('m.active = 1')
            ->setParameter('tag', $tag)
            ->orderBy('m.quality', 'DESC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $models;
    }

    /**
     * Resolve an active model of a capability by providerId or display name.
     * Ties break as in {@see findActiveByTag()}, so the row `GET /v1/models`
     * lists for an id is the row that answers for it.
     */
    public function findActiveByTagAndIdentity(string $tag, string $identity): ?Model
    {
        /** @var Model|null $model */
        $model = $this->createQueryBuilder('m')
            ->where('m.tag = :tag')
            ->andWhere('m.active = 1')
            ->andWhere('(m.providerId = :identity OR m.name = :identity)')
            ->setParameter('tag', $tag)
            ->setParameter('identity', $identity)
            ->orderBy('m.quality', 'DESC')
            ->addOrderBy('m.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $model;
    }

    /**
     * BIDs of retired models that a prompt still pins as its `aiModel`.
     *
     * @return list<int>
     */
    public function findRetiredIdsPinnedByPrompts(): array
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(<<<'SQL'
            SELECT DISTINCT m.BID
              FROM BPROMPTMETA pm
              JOIN BMODELS m ON m.BID = CAST(pm.BMETAVALUE AS UNSIGNED)
             WHERE pm.BMETAKEY = :key
               AND m.BRETIREDON IS NOT NULL
             ORDER BY m.BID
        SQL);
        $statement->bindValue('key', 'aiModel');

        return array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
    }

    /**
     * The active model that serves a retired BID now.
     *
     * Walks BSUCCESSORID until an active row that is not itself retired (an
     * operator can switch a retired row back on). Null when the BID is
     * unknown, not retired, or its chain ends without such a model. Reads through
     * DBAL so a seeder sees the rows the retirement seeder just wrote, not
     * the entity manager's identity map. A cycle ends the walk.
     */
    public function findLiveSuccessorId(int $retiredId): ?int
    {
        $connection = $this->getEntityManager()->getConnection();
        $visited = [];
        $current = $retiredId;

        while (!isset($visited[$current])) {
            $visited[$current] = true;

            $statement = $connection->prepare('SELECT BACTIVE, BRETIREDON, BSUCCESSORID FROM BMODELS WHERE BID = :bid');
            $statement->bindValue('bid', $current);
            $row = $statement->executeQuery()->fetchAssociative();
            if (false === $row) {
                return null;
            }

            if ($current !== $retiredId && 1 === (int) $row['BACTIVE'] && null === $row['BRETIREDON']) {
                return $current;
            }
            if ($current === $retiredId && null === $row['BRETIREDON']) {
                return null;
            }

            $next = null === $row['BSUCCESSORID'] ? 0 : (int) $row['BSUCCESSORID'];
            if ($next <= 0) {
                return null;
            }
            $current = $next;
        }

        return null;
    }
}
