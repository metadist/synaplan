<?php

declare(strict_types=1);

namespace App\Seed;

use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Lock\LockFactory;

/**
 * Idempotent seeder for the AI model catalog (BMODELS).
 *
 * Behaviour per row (decided in {@see decideAction()}):
 *
 *   1. **No DB row yet** → INSERT the catalog values + fingerprint.
 *      New models added to ModelCatalog land in the database on next deploy.
 *   2. **DB row exists, fingerprint stored, row still matches stored fingerprint**:
 *        - if catalog values differ → UPDATE catalog-owned columns + fingerprint
 *          ("code change rolled out to a row that nobody touched").
 *        - if catalog values are identical → SKIP (already in sync, no write).
 *   3. **DB row exists but values differ from the stored fingerprint** → PRESERVE.
 *      An admin edited the row via /config/ai-models after we last seeded it; we
 *      MUST NOT overwrite their changes on container restart. A price-only
 *      mismatch on a `pricePinned` catalog row is the exception: the pin says
 *      the catalog price wins, and the non-price fields still match, so the
 *      catalog price is applied.
 *   3b. **DB row is stamped `__price_owner = litellm`** and the fingerprint
 *      matches the row (the sync refreshed it). LiteLLM keeps the price until
 *      the catalog price changes or the row is `pricePinned`. A non-price
 *      catalog change is still applied, with the LiteLLM price left in place.
 *   4. **DB row exists with no fingerprint at all** (legacy row predating the
 *      fingerprint mechanism):
 *        - if the row already matches the catalog exactly → silently adopt by
 *          writing the fingerprint (no visible change to the user).
 *        - otherwise → PRESERVE (assume the operator customised it manually,
 *          err on the side of not destroying data).
 *
 * Which DB row is "the" row of a catalog entry is not decided by its number
 * ({@see place()}). The id in the catalog is where the row goes while that id
 * is free. BMODELS also holds rows made at runtime (an administrator's "Add
 * model", an endpoint import); when one of them has the id, the catalog model
 * is inserted under the next free id and marked with its catalog entry
 * ({@see ModelCatalog::ORIGIN_KEY}), so it is found again there, also after
 * an administrator renamed it, and a later catalog entry whose number
 * happens to be that id never takes it. Readers
 * resolve a key the same way ({@see ModelCatalog::localId()}).
 *
 * A run holds a lock shared by all nodes: `app:seed` runs on every container
 * start, and two runs that both saw a taken id would each add the model.
 *
 * Result: container startup only touches BMODELS for new models or genuine
 * code-side changes against untouched rows. Operator overrides survive every
 * restart, and we no longer issue dozens of redundant writes per boot.
 *
 * In dev/test the seeder additionally upserts mock test-models with negative IDs
 * (so they cannot collide with the auto-increment range used by real catalog
 * rows). The same fingerprint protection applies to them. In `test`, the seeder
 * also flips test models to selectable/showWhenFree so the admin UI exposes them
 * in the E2E stack.
 */
#[AsTaggedItem(priority: 350)]
final readonly class ModelSeeder implements SeederInterface
{
    /**
     * Mock models for E2E/CI stacks. Negative IDs cannot collide with auto-increment.
     * Routed through TestProvider/OllamaProvider stubs.
     */
    public const TEST_MODELS = [
        ['id' => -1, 'service' => 'test', 'name' => 'test-model',      'tag' => 'chat',       'providerId' => 'test-model', 'features' => ['tool_use']],
        ['id' => -2, 'service' => 'test', 'name' => 'test-vectorize',  'tag' => 'vectorize',  'providerId' => 'test-vectorize'],
        ['id' => -3, 'service' => 'test', 'name' => 'test-pic2text',   'tag' => 'pic2text',   'providerId' => 'test-pic2text'],
        ['id' => -4, 'service' => 'test', 'name' => 'test-text2pic',   'tag' => 'text2pic',   'providerId' => 'test-text2pic'],
        ['id' => -5, 'service' => 'test', 'name' => 'test-text2vid',   'tag' => 'text2vid',   'providerId' => 'test-text2vid'],
        ['id' => -6, 'service' => 'test', 'name' => 'test-sound2text', 'tag' => 'sound2text', 'providerId' => 'test-sound2text'],
        ['id' => -7, 'service' => 'test', 'name' => 'test-text2sound', 'tag' => 'text2sound', 'providerId' => 'test-text2sound'],
        ['id' => -10, 'service' => 'ollama', 'name' => 'stub-chat-model',  'tag' => 'chat',      'providerId' => 'stub-chat-model'],
        ['id' => -11, 'service' => 'ollama', 'name' => 'stub-embed-model', 'tag' => 'vectorize', 'providerId' => 'stub-embed-model'],
    ];

    /**
     * Research refuses a model id below 1, so its E2E needs a test chat model
     * with a positive id. Seeded in `test` only, far above the catalog range so
     * a later catalog row can never land on it, and offered in no model menu.
     */
    public const RESEARCH_TEST_MODEL = ['id' => 900001, 'service' => 'test', 'name' => 'test-model-research', 'tag' => 'chat', 'providerId' => 'test-model-research'];

    private const ACTION_INSERT = 'insert';
    private const ACTION_UPDATE = 'update';
    private const ACTION_UPDATE_KEEP_PRICE = 'update_keep_price';
    private const ACTION_PRESERVE = 'preserve';
    private const ACTION_SKIP = 'skip';

    private const LOCK = 'seed:models';
    private const LOCK_TTL_SECONDS = 300;

    public function __construct(
        private Connection $connection,
        private string $environment,
        private LockFactory $locks,
    ) {
    }

    public function label(): string
    {
        return 'models';
    }

    public function description(): string
    {
        return 'BMODELS';
    }

    public function seed(): SeedResult
    {
        // The state is read inside the lock, so a run that waited sees what
        // the run before it wrote.
        $lock = $this->locks->createLock(self::LOCK, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);

        try {
            return $this->reconcile();
        } finally {
            $lock->release();
        }
    }

    private function reconcile(): SeedResult
    {
        $existing = $this->loadExistingRowsById();
        $counters = [
            self::ACTION_INSERT => 0,
            self::ACTION_UPDATE => 0,
            self::ACTION_PRESERVE => 0,
            self::ACTION_SKIP => 0,
        ];

        if (in_array($this->environment, ['dev', 'test'], true)) {
            $testModels = self::TEST_MODELS;
            if ('test' === $this->environment) {
                $testModels[] = self::RESEARCH_TEST_MODEL;
            }
            foreach ($testModels as $base) {
                $json = ['description' => 'Mock model for E2E/CI. No API key required.'];
                if (isset($base['features'])) {
                    $json['features'] = $base['features'];
                }
                $row = array_merge($base, [
                    'selectable' => 0,
                    'active' => 1,
                    'priceIn' => 0,
                    'inUnit' => '-',
                    'priceOut' => 0,
                    'outUnit' => '-',
                    'quality' => 1,
                    'rating' => 0,
                    'json' => $json,
                ]);
                unset($row['features']);
                $action = $this->processRow($row, $existing[$row['id']] ?? null);
                ++$counters[$action];
            }

            if ('test' === $this->environment) {
                $this->connection->executeStatement(
                    'UPDATE BMODELS SET BSELECTABLE = 1, BSHOWWHENFREE = 1 WHERE BID < 0'
                );
            }
        }

        $existing = $this->markRowsAddedBeforeMarks($existing);
        $entries = $this->idsByEntry($existing);
        $notes = [];
        $waiting = [];
        foreach (ModelCatalog::all() as $catalog) {
            [$row, $held] = $this->place($catalog, $existing, $entries);
            if (null === $row['id']) {
                // Added last. An insert without an id takes the next free
                // one, and that must not be an id a catalog row of this same
                // run is still to be written at.
                $waiting[] = $row;
                continue;
            }
            ++$counters[$this->processRow($row, $held)];
        }

        foreach ($waiting as $row) {
            ++$counters[$this->processRow($row, null)];
            $notes[] = sprintf(
                'Id %d holds %s, so %s was added under id %d.',
                (int) $row['catalogId'],
                $this->describe($existing[$row['catalogId']]),
                $this->describe($row),
                (int) $this->connection->lastInsertId(),
            );
        }

        return new SeedResult(
            'models',
            inserted: $counters[self::ACTION_INSERT],
            updated: $counters[self::ACTION_UPDATE],
            skipped: $counters[self::ACTION_SKIP],
            preserved: $counters[self::ACTION_PRESERVE],
            notes: $notes,
        );
    }

    /**
     * The row a catalog entry is reconciled against, and the id it is
     * written under. The same rule, in the same order, as
     * {@see ModelCatalog::localId()}:
     *
     *   1. The unmarked row at the catalog's id, when it is the same model or
     *      carries a fingerprint.
     *   2. A row marked as this entry: an earlier run added it under another
     *      id because the catalog's id was taken.
     *   3. The catalog's id is free: insert there.
     *   4. Another model holds the id (a row made at runtime, or a row marked
     *      as another entry): insert under the next free id (`'id' => null`).
     *
     * @param array<string, mixed>             $catalog
     * @param array<int, array<string, mixed>> $existing indexed by BID
     * @param array<int, int>                  $entries  {@see idsByEntry()}
     *
     * @return array{array<string, mixed>, array<string, mixed>|null} the catalog row with the id to write and its entry, and the DB row behind it
     */
    private function place(array $catalog, array $existing, array $entries): array
    {
        $entry = (int) $catalog['id'];
        $catalog['catalogId'] = $entry;

        $atId = $existing[$entry] ?? null;
        if (null !== $atId && ModelCatalog::holdsEntry($catalog, $atId)) {
            return [$catalog, $atId];
        }

        $marked = $entries[$entry] ?? null;
        if (null !== $marked) {
            return [array_merge($catalog, ['id' => $marked]), $existing[$marked]];
        }

        return null === $atId ? [$catalog, null] : [array_merge($catalog, ['id' => null]), null];
    }

    /**
     * Where each marked catalog entry sits under another id: entry => the
     * lowest such BID.
     *
     * @param array<int, array<string, mixed>> $existing indexed by BID
     *
     * @return array<int, int>
     */
    private function idsByEntry(array $existing): array
    {
        $ids = [];
        foreach ($existing as $id => $row) {
            $entry = ModelCatalog::origin($row);
            if (null !== $entry && $entry !== $id) {
                $ids[$entry] = min($ids[$entry] ?? $id, $id);
            }
        }

        return $ids;
    }

    /**
     * Marks the rows an earlier release added under another id without a
     * mark: fingerprint, no mark, the same model as a catalog entry whose own
     * id holds another model, and not on any catalog entry's id. Without the
     * mark the entry would be added a second time. Returns the rows as they
     * are after the marks.
     *
     * @param array<int, array<string, mixed>> $existing indexed by BID
     *
     * @return array<int, array<string, mixed>>
     */
    private function markRowsAddedBeforeMarks(array $existing): array
    {
        $catalog = [];
        foreach (ModelCatalog::all() as $row) {
            $catalog[(int) $row['id']] = $row;
        }

        $unmarked = [];
        foreach ($existing as $id => $row) {
            if (!isset($catalog[$id]) && null === ModelCatalog::origin($row) && is_string($row['json'][ModelCatalog::FINGERPRINT_KEY] ?? null)) {
                $identity = ModelCatalog::identity($row);
                $unmarked[$identity] = min($unmarked[$identity] ?? $id, $id);
            }
        }
        if ([] === $unmarked) {
            return $existing;
        }

        $marked = $this->idsByEntry($existing);
        foreach ($catalog as $entry => $row) {
            $id = $unmarked[ModelCatalog::identity($row)] ?? null;
            $atId = $existing[$entry] ?? null;
            if (null === $id || isset($marked[$entry]) || null === $atId || ModelCatalog::holdsEntry($row, $atId)) {
                continue;
            }

            $this->connection->executeStatement(
                'UPDATE BMODELS SET BJSON = JSON_SET(BJSON, :path, :entry) WHERE BID = :id',
                ['path' => '$.'.ModelCatalog::ORIGIN_KEY, 'entry' => $entry, 'id' => $id],
            );
            $existing[$id]['json'][ModelCatalog::ORIGIN_KEY] = $entry;
        }

        return $existing;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function describe(array $row): string
    {
        return sprintf('%s (%s, %s)', (string) ($row['name'] ?? ''), (string) ($row['service'] ?? ''), (string) ($row['tag'] ?? ''));
    }

    /**
     * Apply the decision returned by {@see decideAction()} and return its label
     * so the caller can tally per-bucket counts.
     *
     * @param array<string, mixed>      $catalog  catalog-side row (source of truth)
     * @param array<string, mixed>|null $existing DB row in catalog shape (null → not in DB)
     */
    private function processRow(array $catalog, ?array $existing): string
    {
        $action = $this->decideAction($catalog, $existing);

        if (self::ACTION_UPDATE_KEEP_PRICE === $action && null !== $existing) {
            ModelCatalog::upsert(
                $this->connection,
                CatalogPriceOwnership::mergeKeepingLiteLlmPrice($existing, $catalog),
            );

            return self::ACTION_UPDATE;
        }

        if (self::ACTION_INSERT === $action || self::ACTION_UPDATE === $action) {
            ModelCatalog::upsert($this->connection, $catalog);
        }

        return $action;
    }

    /**
     * Pure decision function — does NOT touch the database. Extracted to keep
     * the table at the top of this class auditable and to make the algorithm
     * trivially unit-testable (see ModelSeederTest).
     *
     * @param array<string, mixed>      $catalog
     * @param array<string, mixed>|null $existing
     */
    private function decideAction(array $catalog, ?array $existing): string
    {
        if (null === $existing) {
            return self::ACTION_INSERT;
        }

        $stored = $existing['json'][ModelCatalog::FINGERPRINT_KEY] ?? null;
        $current = ModelCatalog::fingerprint($existing);
        $desired = ModelCatalog::fingerprint($catalog);

        if (!is_string($stored)) {
            // Legacy row predating the fingerprint mechanism. We can only safely
            // claim it as catalog-managed if it already matches the catalog
            // values bit-for-bit; otherwise we have no way of telling apart a
            // forgotten manual edit from a stale catalog version, so we leave
            // the row untouched.
            return $current === $desired ? self::ACTION_UPDATE : self::ACTION_PRESERVE;
        }

        if ($stored !== $current) {
            // Row was edited via the admin UI after we last seeded it. Preserve,
            // unless the catalog pins the price and nothing but the price moved:
            // that pin is the explicit "catalog wins" override.
            if (CatalogPriceOwnership::isPricePinned($catalog)
                && CatalogPriceOwnership::nonPriceCatalogMatches($existing, $catalog)) {
                return self::ACTION_UPDATE;
            }

            return self::ACTION_PRESERVE;
        }

        if (CatalogPriceOwnership::shouldKeepLiteLlmPrice($existing, $catalog)) {
            if (CatalogPriceOwnership::nonPriceCatalogMatches($existing, $catalog)) {
                return self::ACTION_SKIP;
            }

            return self::ACTION_UPDATE_KEEP_PRICE;
        }

        if ($desired === $stored) {
            return self::ACTION_SKIP;
        }

        // Row matches the previously-seeded fingerprint, but the catalog has
        // moved on (e.g. price update shipped in a release). Roll the change in.
        return self::ACTION_UPDATE;
    }

    /**
     * Load every BMODELS row in catalog shape so the per-row decision logic does
     * not have to issue N SELECTs.
     *
     * @return array<int, array<string, mixed>> indexed by BID
     */
    private function loadExistingRowsById(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT BID, BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS'
        );

        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['BID']] = [
                'id' => (int) $row['BID'],
                'service' => (string) $row['BSERVICE'],
                'name' => (string) $row['BNAME'],
                'tag' => (string) $row['BTAG'],
                'providerId' => (string) $row['BPROVID'],
                'priceIn' => (float) $row['BPRICEIN'],
                'inUnit' => (string) $row['BINUNIT'],
                'priceOut' => (float) $row['BPRICEOUT'],
                'outUnit' => (string) $row['BOUTUNIT'],
                'quality' => (float) $row['BQUALITY'],
                'rating' => (float) $row['BRATING'],
                'json' => $this->decodeJson($row['BJSON'] ?? null),
            ];
        }

        return $byId;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (!is_string($raw) || '' === $raw) {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
