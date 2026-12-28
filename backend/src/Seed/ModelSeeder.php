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
 *   1. **No row has its key** → INSERT the catalog values, fingerprint and
 *      key. New models added to ModelCatalog land in the database on next
 *      deploy.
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
 * Every row but a preserved one is also billed at the price it shows: an open
 * price interval that says another is closed, unless an administrator set it
 * ({@see CatalogPriceIntervals}).
 *
 * A catalog row is found by its key, never by its number: BMODELS.BCATALOGKEY
 * holds {@see ModelCatalog::key()} on every row the catalog wrote. A new
 * catalog model goes under the id the catalog names while that is free, else
 * under the next free id. BMODELS also holds rows made at runtime (an
 * administrator's "Add model", an endpoint import); those have no key, and a
 * catalog model whose id one of them holds is added beside it. Rows written
 * before the key existed get theirs on the first run ({@see adopt()}).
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
        $entries = [...$this->testEntries(), ...ModelCatalog::all()];
        $rows = $this->adopt($entries, $this->loadExistingRowsById());
        $ids = [];
        foreach ($rows as $id => $row) {
            if (null !== $row['catalogKey']) {
                $ids[$row['catalogKey']] = $id;
            }
        }

        $counters = [
            self::ACTION_INSERT => 0,
            self::ACTION_UPDATE => 0,
            self::ACTION_PRESERVE => 0,
            self::ACTION_SKIP => 0,
        ];
        $priceIntervals = new CatalogPriceIntervals($this->connection);
        $openIntervals = $priceIntervals->open();
        $notes = [];
        $waiting = [];
        foreach ($entries as $entry) {
            $id = $ids[ModelCatalog::key($entry)] ?? null;
            if (null !== $id) {
                $action = $this->processRow(array_merge($entry, ['id' => $id, 'catalogId' => $entry['id']]), $rows[$id]);
                ++$counters[$action];
                $interval = self::ACTION_PRESERVE === $action ? null : $openIntervals[$id] ?? null;
                // LiteLLM's price stays in the row; otherwise the row now holds the catalog's.
                $row = CatalogPriceOwnership::shouldKeepLiteLlmPrice($rows[$id], $entry) ? $rows[$id] : $entry;
                if (null !== $interval && CatalogPriceIntervals::isStale($interval, $row)) {
                    $priceIntervals->close($interval);
                    $notes[] = sprintf(
                        '%s (id %d) is billed at the price it shows again. An open price interval said otherwise (%s in, %s out, %s cached) and was closed.',
                        $this->describe($entry),
                        $id,
                        (float) $interval['BPRICEIN'],
                        (float) $interval['BPRICEOUT'],
                        null === $interval['BCACHEPRICEIN'] ? 'default' : (float) $interval['BCACHEPRICEIN'],
                    );
                }
            } elseif (isset($rows[$entry['id']])) {
                // Added last. An insert without an id takes the next free
                // one, and that must not be an id an entry of this same run
                // is still to be written at.
                $waiting[] = $entry;
            } else {
                ModelCatalog::insert($this->connection, $entry);
                ++$counters[self::ACTION_INSERT];
            }
        }

        foreach ($waiting as $entry) {
            $id = ModelCatalog::insert($this->connection, array_merge($entry, ['id' => null, 'catalogId' => $entry['id']]));
            ++$counters[self::ACTION_INSERT];
            $notes[] = sprintf(
                'Id %d holds %s, so %s was added under id %d.',
                (int) $entry['id'],
                $this->describe($rows[$entry['id']]),
                $this->describe($entry),
                $id,
            );
        }

        if ('test' === $this->environment) {
            $this->connection->executeStatement(
                'UPDATE BMODELS SET BSELECTABLE = 1, BSHOWWHENFREE = 1 WHERE BID < 0'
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
     * The mock models of the dev and test stacks, in catalog shape.
     *
     * @return list<array<string, mixed>>
     */
    private function testEntries(): array
    {
        if (!in_array($this->environment, ['dev', 'test'], true)) {
            return [];
        }

        $models = self::TEST_MODELS;
        if ('test' === $this->environment) {
            $models[] = self::RESEARCH_TEST_MODEL;
        }

        $entries = [];
        foreach ($models as $base) {
            $json = ['description' => 'Mock model for E2E/CI. No API key required.'];
            if (isset($base['features'])) {
                $json['features'] = $base['features'];
            }
            unset($base['features']);
            $entries[] = array_merge($base, [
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
        }

        return $entries;
    }

    /**
     * Gives its key to each row an earlier release wrote for an entry, before
     * BMODELS.BCATALOGKEY existed, and returns the rows as they are then.
     * Such a row is, in this order:
     *
     *   1. the row at the entry's own id, when it carries no mark and is the
     *      same model or was seeded (it has a fingerprint; an administrator
     *      may have renamed it since);
     *   2. a row marked as the entry ({@see ModelCatalog::ORIGIN_KEY}): it
     *      was added under another id because the entry's own was taken. It
     *      keeps the mark for the nodes of the release before;
     *   3. a seeded row of the same model without a mark that is at no
     *      entry's own id and no retired model's: added under another id
     *      before marks existed. A retired model the catalog dropped keeps
     *      its row, also when a later entry is the same model again.
     *
     * A row with a key is never given another. A row that is none of these
     * (a model an administrator added) keeps none, and the entry is added
     * beside it.
     *
     * @param list<array<string, mixed>>       $entries
     * @param array<int, array<string, mixed>> $rows    indexed by BID
     *
     * @return array<int, array<string, mixed>>
     */
    private function adopt(array $entries, array $rows): array
    {
        $keyed = array_flip(array_filter(array_column($rows, 'catalogKey')));
        $takenIds = array_flip([
            ...array_map(static fn (array $entry): int => (int) $entry['id'], $entries),
            ...array_keys(ModelCatalog::retirements()),
        ]);

        foreach ($entries as $entry) {
            $key = ModelCatalog::key($entry);
            $id = isset($keyed[$key]) ? null : $this->legacyRowOf($entry, $rows, $takenIds);
            if (null === $id) {
                continue;
            }

            $this->connection->executeStatement(
                'UPDATE BMODELS SET BCATALOGKEY = ? WHERE BID = ? AND BCATALOGKEY IS NULL',
                [$key, $id],
            );
            $rows[$id]['catalogKey'] = $key;
            $keyed[$key] = true;
        }

        return $rows;
    }

    /**
     * The row without a key that an earlier release wrote for an entry
     * ({@see adopt()}), or null.
     *
     * @param array<string, mixed>             $entry
     * @param array<int, array<string, mixed>> $rows     indexed by BID, in BID order
     * @param array<int, int>                  $takenIds the own id of every entry and of every retired model, as keys
     */
    private function legacyRowOf(array $entry, array $rows, array $takenIds): ?int
    {
        $own = (int) $entry['id'];
        $identity = ModelCatalog::identity($entry);
        $atOwn = $rows[$own] ?? null;
        if (null !== $atOwn && null === $atOwn['catalogKey'] && 0 === self::mark($atOwn)
            && (ModelCatalog::identity($atOwn) === $identity || self::seeded($atOwn))) {
            return $own;
        }

        $copy = null;
        foreach ($rows as $id => $row) {
            if (null !== $row['catalogKey']) {
                continue;
            }
            $mark = self::mark($row);
            if ($own === $mark) {
                return $id;
            }
            if (null === $copy && 0 === $mark && !isset($takenIds[$id]) && self::seeded($row) && ModelCatalog::identity($row) === $identity) {
                $copy = $id;
            }
        }

        return $copy;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function mark(array $row): int
    {
        return (int) ($row['json'][ModelCatalog::ORIGIN_KEY] ?? 0);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function seeded(array $row): bool
    {
        return is_string($row['json'][ModelCatalog::FINGERPRINT_KEY] ?? null);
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
     * @param array<string, mixed> $catalog  catalog-side row (source of truth), under the id of $existing
     * @param array<string, mixed> $existing DB row in catalog shape
     */
    private function processRow(array $catalog, array $existing): string
    {
        $action = $this->decideAction($catalog, $existing);

        if (self::ACTION_UPDATE_KEEP_PRICE === $action) {
            ModelCatalog::upsert(
                $this->connection,
                CatalogPriceOwnership::mergeKeepingLiteLlmPrice($existing, $catalog),
            );

            return self::ACTION_UPDATE;
        }

        if (self::ACTION_UPDATE === $action) {
            ModelCatalog::upsert($this->connection, $catalog);
        }

        return $action;
    }

    /**
     * Pure decision function — does NOT touch the database. Extracted to keep
     * the table at the top of this class auditable and to make the algorithm
     * trivially unit-testable (see ModelSeederTest).
     *
     * @param array<string, mixed> $catalog
     * @param array<string, mixed> $existing
     */
    private function decideAction(array $catalog, array $existing): string
    {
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
            'SELECT BID, BCATALOGKEY, BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS ORDER BY BID'
        );

        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['BID']] = [
                'id' => (int) $row['BID'],
                'catalogKey' => null === ($row['BCATALOGKEY'] ?? null) ? null : (string) $row['BCATALOGKEY'],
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
