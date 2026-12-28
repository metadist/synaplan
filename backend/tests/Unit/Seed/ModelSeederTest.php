<?php

declare(strict_types=1);

namespace App\Tests\Unit\Seed;

use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Drives ModelSeeder's per-row decision logic against a mocked Connection so we
 * can assert which BMODELS rows actually get touched in each scenario.
 *
 * The scenarios exercised here mirror ModelSeeder's full decision table,
 * including both fingerprinted rows and legacy rows with no stored fingerprint:
 *   - row missing                       → INSERT
 *   - fingerprint matches,
 *     catalog code changed              → UPDATE
 *   - row was UI-edited
 *     (fingerprint mismatch)            → PRESERVE (no write)
 *   - row matches catalog and
 *     fingerprint identical             → SKIP (no write)
 *   - legacy row matches catalog
 *     (no fingerprint)                  → adopt via UPDATE
 *   - legacy row diverges from catalog
 *     (no fingerprint)                  → PRESERVE (no write)
 *
 * The mock counts each executeStatement() invocation so we can verify both the
 * SeedResult counters AND that no surprise writes leak through.
 */
final class ModelSeederTest extends TestCase
{
    public function testInsertsCatalogRowsWhenDatabaseIsEmpty(): void
    {
        // An insert and the statement that gives the row its key, per model.
        $connection = $this->buildConnection(existing: [], expectedWrites: 2 * count(ModelCatalog::all()));
        $seeder = new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore()));

        $result = $seeder->seed();

        $this->assertSame(count(ModelCatalog::all()), $result->inserted);
        $this->assertSame(0, $result->updated);
        $this->assertSame(0, $result->preserved);
        $this->assertSame(0, $result->skipped);
    }

    /**
     * @return iterable<string, array{string, int, bool}>
     */
    public static function environments(): iterable
    {
        $catalog = count(ModelCatalog::all());
        $testModels = count(ModelSeeder::TEST_MODELS);

        // Two statements per insert. test: the research row too, and the
        // statement that makes test models selectable.
        yield 'test' => ['test', 2 * ($catalog + $testModels + 1) + 1, true];
        yield 'dev' => ['dev', 2 * ($catalog + $testModels), false];
        yield 'prod' => ['prod', 2 * $catalog, false];
    }

    #[DataProvider('environments')]
    public function testSeedsTheResearchTestModelInTheTestEnvironmentOnly(string $environment, int $writes, bool $seeded): void
    {
        $ids = [];
        $connection = $this->buildConnection([], $writes, function (array $params) use (&$ids): void {
            if (isset($params[0])) {
                $ids[] = (int) $params[0];
            }
        });

        (new ModelSeeder($connection, $environment, new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame($seeded, in_array(ModelSeeder::RESEARCH_TEST_MODEL['id'], $ids, true));
    }

    public function testTheResearchTestModelCannotMeetACatalogRow(): void
    {
        $highest = max(array_map(static fn (array $row): int => (int) $row['id'], ModelCatalog::all()));

        $this->assertGreaterThan($highest + 100_000, ModelSeeder::RESEARCH_TEST_MODEL['id']);
    }

    public function testSkipsRowsAlreadyInSyncWithStoredFingerprint(): void
    {
        $existing = [];
        foreach (ModelCatalog::all() as $row) {
            $existing[] = $this->stampFingerprint($row);
        }

        $connection = $this->buildConnection(existing: $existing, expectedWrites: 0);
        $seeder = new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore()));

        $result = $seeder->seed();

        $this->assertSame(0, $result->inserted);
        $this->assertSame(0, $result->updated);
        $this->assertSame(0, $result->preserved);
        $this->assertSame(count(ModelCatalog::all()), $result->skipped);
    }

    public function testUpdatesRowWhenCatalogValueChangesAndRowIsUntouched(): void
    {
        // Simulate the situation right after a catalog code change: every row
        // in the DB still carries the previously-seeded fingerprint, but the
        // first model now differs from what's in code (newer release shipped a
        // price update).
        $catalog = ModelCatalog::all();
        $existing = [];
        foreach ($catalog as $row) {
            $existing[] = $this->stampFingerprint($row);
        }

        $stale = array_merge($catalog[0], ['priceIn' => 999.99]);
        $existing[0] = $this->stampFingerprint($stale);

        $connection = $this->buildConnection(existing: $existing, expectedWrites: 1);
        $seeder = new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore()));

        $result = $seeder->seed();

        $this->assertSame(1, $result->updated);
        $this->assertSame(0, $result->inserted);
        $this->assertSame(0, $result->preserved);
        $this->assertSame(count($catalog) - 1, $result->skipped);
    }

    public function testPreservesRowEditedViaAdminUi(): void
    {
        // Same starting point as above, but this time the divergence comes from
        // an admin edit on /config/ai-models — the row's price changed AFTER
        // the fingerprint was recorded, so we must leave it alone.
        $catalog = ModelCatalog::all();
        $existing = [];
        foreach ($catalog as $row) {
            $existing[] = $this->stampFingerprint($row);
        }

        $existing[0]['priceIn'] = 7.77;

        $connection = $this->buildConnection(existing: $existing, expectedWrites: 0);
        $seeder = new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore()));

        $result = $seeder->seed();

        $this->assertSame(1, $result->preserved);
        $this->assertSame(0, $result->inserted);
        $this->assertSame(0, $result->updated);
        $this->assertSame(count($catalog) - 1, $result->skipped);
    }

    public function testKeepsLiteLlmPriceWhenCatalogPriceHasNotMoved(): void
    {
        $catalog = ModelCatalog::all();
        $target = $this->pricedCatalogRow($catalog);
        $synced = $target;
        $synced['priceIn'] = 123.456;
        $synced['priceOut'] = 654.321;
        $synced['json'][CatalogPriceOwnership::PRICE_OWNER_KEY] = CatalogPriceOwnership::PRICE_OWNER_LITELLM;
        $synced['json'][CatalogPriceOwnership::CATALOG_PRICE_AT_SYNC_KEY] = CatalogPriceOwnership::snapshot($target);
        $synced = $this->stampFingerprint($synced);

        $existing = [];
        foreach ($catalog as $row) {
            $existing[] = ((int) $row['id'] === (int) $target['id'])
                ? $synced
                : $this->stampFingerprint($row);
        }

        $connection = $this->buildConnection(existing: $existing, expectedWrites: 0);
        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(0, $result->updated);
        $this->assertSame(0, $result->preserved);
        $this->assertSame(count($catalog), $result->skipped);
    }

    public function testAppliesCatalogPriceWhenItMovedSinceTheSync(): void
    {
        $catalog = ModelCatalog::all();
        $target = $this->pricedCatalogRow($catalog);
        $synced = $target;
        $synced['priceIn'] = 123.456;
        $synced['priceOut'] = 654.321;
        $snapshot = CatalogPriceOwnership::snapshot($target);
        $snapshot['priceIn'] = 0.01;
        $synced['json'][CatalogPriceOwnership::PRICE_OWNER_KEY] = CatalogPriceOwnership::PRICE_OWNER_LITELLM;
        $synced['json'][CatalogPriceOwnership::CATALOG_PRICE_AT_SYNC_KEY] = $snapshot;
        $synced = $this->stampFingerprint($synced);

        $existing = [];
        foreach ($catalog as $row) {
            $existing[] = ((int) $row['id'] === (int) $target['id'])
                ? $synced
                : $this->stampFingerprint($row);
        }

        $writtenPrice = null;
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: 1,
            onWrite: function (array $params) use (&$writtenPrice): void {
                $writtenPrice = $params[7];
            },
        );
        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(1, $result->updated);
        $this->assertSame(0, $result->preserved);
        $this->assertEqualsWithDelta((float) $target['priceIn'], (float) $writtenPrice, 0.000001);
    }

    public function testAppliesNonPriceCatalogChangeWithoutClobberingLiteLlmPrice(): void
    {
        $catalog = ModelCatalog::all();
        $target = $this->pricedCatalogRow($catalog);
        $synced = $target;
        $synced['name'] = 'Stale display name';
        $synced['priceIn'] = 123.456;
        $synced['priceOut'] = 654.321;
        $synced['json'][CatalogPriceOwnership::PRICE_OWNER_KEY] = CatalogPriceOwnership::PRICE_OWNER_LITELLM;
        $synced['json'][CatalogPriceOwnership::CATALOG_PRICE_AT_SYNC_KEY] = CatalogPriceOwnership::snapshot($target);
        $synced = $this->stampFingerprint($synced);

        $existing = [];
        foreach ($catalog as $row) {
            $existing[] = ((int) $row['id'] === (int) $target['id'])
                ? $synced
                : $this->stampFingerprint($row);
        }

        $written = null;
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: 1,
            onWrite: function (array $params) use (&$written): void {
                $written = $params;
            },
        );
        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(1, $result->updated);
        $this->assertSame(0, $result->preserved);
        self::assertIsArray($written);
        $this->assertSame($target['name'], $written[2]);
        $this->assertEqualsWithDelta(123.456, (float) $written[7], 0.000001);
        $this->assertEqualsWithDelta(654.321, (float) $written[9], 0.000001);
    }

    public function testPinnedCatalogPriceWinsOverAPriceOnlyDrift(): void
    {
        $seeder = new ModelSeeder($this->createStub(Connection::class), 'prod', new LockFactory(new InMemoryStore()));
        $decide = new \ReflectionMethod(ModelSeeder::class, 'decideAction');
        $catalog = $this->pricedCatalogRow(ModelCatalog::all());
        $existing = $this->stampFingerprint($catalog);
        $existing['priceIn'] = 42.0;
        $catalog['json'][CatalogPriceOwnership::PRICE_PINNED_KEY] = true;

        $this->assertSame('update', $decide->invoke($seeder, $catalog, $existing));

        $existing['name'] = 'Operator renamed this model';
        $this->assertSame('preserve', $decide->invoke($seeder, $catalog, $existing));
    }

    public function testAdoptsLegacyRowThatMatchesCatalogExactly(): void
    {
        // Legacy row predating the fingerprint: same values as the catalog,
        // BJSON has no fingerprint key. Safe to silently claim by writing the
        // fingerprint — no user-visible field changes.
        $target = ModelCatalog::all()[0];
        $legacy = array_merge($target, ['catalogKey' => ModelCatalog::key($target)]);
        unset($legacy['json'][ModelCatalog::FINGERPRINT_KEY]);

        $existing = $this->seedExistingFromCatalog([$target['id'] => $legacy]);

        $connection = $this->buildConnection(existing: $existing, expectedWrites: 1);
        $seeder = new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore()));

        $result = $seeder->seed();

        $this->assertSame(1, $result->updated);
        $this->assertSame(0, $result->preserved);
    }

    public function testPreservesLegacyRowThatDivergesFromCatalog(): void
    {
        // Legacy row whose price differs from the catalog AND has no
        // fingerprint — could be a forgotten manual edit OR a stale seed; we
        // can't tell, so we err on the side of preserving operator data.
        $target = ModelCatalog::all()[0];
        $legacy = array_merge($target, ['catalogKey' => ModelCatalog::key($target), 'priceIn' => 13.13]);
        unset($legacy['json'][ModelCatalog::FINGERPRINT_KEY]);

        $existing = $this->seedExistingFromCatalog([$target['id'] => $legacy]);

        $connection = $this->buildConnection(existing: $existing, expectedWrites: 0);
        $seeder = new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore()));

        $result = $seeder->seed();

        $this->assertSame(1, $result->preserved);
        $this->assertSame(0, $result->updated);
        $this->assertSame([], $result->notes, 'the same model with another price is an edit; it stays where it is');
    }

    /**
     * An administrator added a model, and it took the id a later release
     * gave a catalog model. Both stay: the catalog model is added under the
     * next free id with its key, and the administrator's row is not touched.
     */
    public function testACatalogModelWhoseIdIsTakenIsAddedUnderAFreeId(): void
    {
        $target = ModelCatalog::all()[0];
        $writes = [];
        $connection = $this->buildConnection(
            existing: $this->seedExistingFromCatalog([$target['id'] => $this->handAddedModel($target['id'])]),
            expectedWrites: 2,
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );
        // @phpstan-ignore-next-line method.notFound
        $connection->method('lastInsertId')->willReturn(4711);

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(1, $result->inserted);
        $this->assertSame(0, $result->preserved);
        $this->assertNull($writes[0][0], 'no id is named, so the database gives the next free one');
        $this->assertSame($target['providerId'], $writes[0][6]);
        $this->assertSame(
            (int) $target['id'],
            json_decode((string) $writes[0][15], true, flags: \JSON_THROW_ON_ERROR)[ModelCatalog::ORIGIN_KEY] ?? null,
            'a node of the release before finds the row only by its mark',
        );
        $this->assertSame([ModelCatalog::key($target), 4711], $writes[1]);
        $this->assertSame([
            sprintf(
                'Id %d holds Hand-added model (Ollama, chat), so %s (%s, %s) was added under id 4711.',
                $target['id'],
                $target['name'],
                $target['service'],
                $target['tag'],
            ),
        ], $result->notes);
    }

    /**
     * On the next run the catalog model is found by its key, under the id it
     * got. Nothing is inserted a second time.
     */
    public function testACatalogModelUnderAnotherIdIsFoundByItsKey(): void
    {
        $target = ModelCatalog::all()[0];
        $existing = $this->seedExistingFromCatalog([$target['id'] => $this->handAddedModel($target['id'])]);
        $existing[] = $this->stampFingerprint(array_merge($target, ['id' => 4711]));
        $connection = $this->buildConnection(existing: $existing, expectedWrites: 0);

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(0, $result->inserted);
        $this->assertSame(0, $result->preserved);
        $this->assertSame(count(ModelCatalog::all()), $result->skipped);
        $this->assertSame([], $result->notes);
    }

    /**
     * A catalog change reaches the model under the id it has here, and never
     * the other model that holds the catalog's id.
     */
    public function testACatalogChangeReachesAModelUnderAnotherId(): void
    {
        $target = ModelCatalog::all()[0];
        $existing = $this->seedExistingFromCatalog([$target['id'] => $this->handAddedModel($target['id'])]);
        $existing[] = $this->stampFingerprint(array_merge($target, ['id' => 4711, 'priceIn' => 999.99]));
        $writes = [];
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: 1,
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(1, $result->updated);
        $this->assertSame(4711, $writes[0][0]);
        $this->assertSame($target['providerId'], $writes[0][6]);
    }

    /**
     * The row at a catalog model's id carries another catalog model's key:
     * that model was put there because its own id was taken. The catalog
     * model does not take the row over; it is added under a free id.
     */
    public function testARowWithAnotherCatalogModelsKeyIsNotTakenOver(): void
    {
        $catalog = ModelCatalog::all();
        [$first, $second] = [$catalog[0], $catalog[1]];
        $existing = $this->seedExistingFromCatalog([
            $first['id'] => $this->handAddedModel($first['id']),
            $second['id'] => $this->stampFingerprint(array_merge($first, ['id' => $second['id']])),
        ]);
        $writes = [];
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: 2,
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(1, $result->inserted);
        $this->assertSame(0, $result->updated, 'the first model keeps the row it has');
        $this->assertNull($writes[0][0]);
        $this->assertSame($second['providerId'], $writes[0][6]);
    }

    /**
     * A new release brings two catalog rows; a hand-added model holds the
     * first one's id, and the second one's id is the next free number. The
     * insert without an id would take that number, so it has to come last.
     */
    public function testACatalogModelAddedUnderAFreeIdNeverTakesAnotherCatalogRowsId(): void
    {
        $catalog = ModelCatalog::all();
        [$first, $second] = [$catalog[0], $catalog[1]];
        $existing = array_values(array_filter(
            $this->seedExistingFromCatalog([$first['id'] => $this->handAddedModel($first['id'])]),
            static fn (array $row): bool => $row['id'] !== $second['id'],
        ));
        $writes = [];
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: 4,
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(2, $result->inserted);
        $this->assertSame($second['id'], $writes[0][0], 'the row with a free id is written at it first');
        $this->assertNull($writes[2][0], 'then the one whose id is taken, under the next free id');
        $this->assertSame($first['providerId'], $writes[2][6]);
    }

    /**
     * Rows written before BMODELS.BCATALOGKEY get their key once, where they
     * are, and nothing else is written. The next run writes nothing
     * ({@see testSkipsRowsAlreadyInSyncWithStoredFingerprint()}).
     */
    public function testRowsWrittenBeforeTheKeyGetItWhereTheyAre(): void
    {
        $existing = array_map(fn (array $row): array => $this->beforeTheKey($this->stampFingerprint($row)), ModelCatalog::all());
        $writes = [];
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: count($existing),
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(count($existing), $result->skipped);
        $this->assertSame(0, $result->inserted);
        $target = ModelCatalog::all()[0];
        $this->assertSame([ModelCatalog::key($target), $target['id']], $writes[0]);
    }

    /**
     * A catalog row an administrator renamed to another model before the key
     * existed keeps its fingerprint: the catalog wrote it once, so it is that
     * row, edited. It gets the key, and no second row is added.
     */
    public function testAnEditedCatalogRowStaysTheCatalogsRow(): void
    {
        $target = ModelCatalog::all()[0];
        $edited = $this->beforeTheKey($this->stampFingerprint($target));
        $edited['providerId'] = 'another-model';
        $writes = [];
        $connection = $this->buildConnection(
            existing: $this->seedExistingFromCatalog([$target['id'] => $edited]),
            expectedWrites: 1,
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(1, $result->preserved);
        $this->assertSame(0, $result->inserted);
        $this->assertSame(ModelCatalog::key($target), $writes[0][0]);
        $this->assertSame([], $result->notes);
    }

    /**
     * An earlier release put a catalog model under another id and marked it,
     * and an administrator renamed it since. The mark says which catalog
     * model it is: the row gets the key, the mark goes, and no second copy
     * is added.
     */
    public function testAMarkedRowGetsTheKeyOfItsCatalogModel(): void
    {
        $target = ModelCatalog::all()[0];
        $renamed = $this->markedAs(4711, $target);
        $renamed['providerId'] = 'renamed-by-admin';
        $existing = $this->seedExistingFromCatalog([$target['id'] => $this->handAddedModel($target['id'])]);
        $existing[] = $renamed;
        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(self::rowsOrNoInterval(array_map([$this, 'toDbRow'], $existing)));
        $connection->expects($this->once())->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $params = []) use (&$statements): int {
                $statements[] = [$sql, $params];

                return 1;
            });

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(0, $result->inserted);
        $this->assertSame(1, $result->preserved);
        $this->assertStringNotContainsString('BJSON', $statements[0][0], 'the row keeps its mark for the release before');
        $this->assertStringContainsString('BCATALOGKEY IS NULL', $statements[0][0]);
        $this->assertSame([ModelCatalog::key($target), 4711], $statements[0][1]);
    }

    /**
     * The first release that added models under another id wrote no mark.
     * Such a row (seeded, the same model, at no catalog model's own id) gets
     * the key and is kept; the model is not added a second time.
     */
    public function testAModelAddedBeforeMarksExistedGetsItsKey(): void
    {
        $target = ModelCatalog::all()[0];
        $existing = $this->seedExistingFromCatalog([$target['id'] => $this->handAddedModel($target['id'])]);
        $existing[] = $this->beforeTheKey($this->stampFingerprint(array_merge($target, ['id' => 4711])));
        $writes = [];
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: 1,
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(0, $result->inserted);
        $this->assertSame(count(ModelCatalog::all()), $result->skipped);
        $this->assertSame([ModelCatalog::key($target), 4711], $writes[0]);
    }

    /**
     * The row at the catalog's id that is the catalog's wins over a marked
     * copy elsewhere, as the lookup before the key did.
     */
    public function testTheRowAtTheCatalogsIdWinsOverAMarkedCopy(): void
    {
        $target = ModelCatalog::all()[0];
        $existing = $this->seedExistingFromCatalog([$target['id'] => $this->beforeTheKey($this->stampFingerprint(array_merge($target, ['priceIn' => 999.99])))]);
        $existing[] = $this->markedAs(4711, $target);
        $writes = [];
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: 2,
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );

        (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame($target['id'], $writes[0][1], 'the key goes to the row at the catalog\'s id');
        $this->assertSame($target['id'], $writes[1][0], 'and so does the catalog change');
    }

    /**
     * A row an earlier release marked as another catalog model, at this
     * catalog model's id, belongs to the other one: it gets the other key,
     * and this model is added under a free id.
     */
    public function testARowMarkedAsAnotherCatalogModelGetsThatKey(): void
    {
        $catalog = ModelCatalog::all();
        [$first, $second] = [$catalog[0], $catalog[1]];
        $existing = $this->seedExistingFromCatalog([
            $first['id'] => $this->handAddedModel($first['id']),
            $second['id'] => $this->markedAs($second['id'], $first),
        ]);
        $writes = [];
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: 3,
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame([ModelCatalog::key($first), $second['id']], $writes[0]);
        $this->assertSame(1, $result->inserted);
        $this->assertNull($writes[1][0]);
        $this->assertSame($second['providerId'], $writes[1][6]);
    }

    /**
     * A retired model the catalog dropped keeps its row, also when a later
     * catalog entry is the same model again: the entry is added beside it.
     */
    public function testTheRowOfADroppedRetiredModelIsNotClaimed(): void
    {
        $target = ModelCatalog::all()[0];
        $dropped = null;
        foreach (array_keys(ModelCatalog::retirements()) as $id) {
            if (null === ModelCatalog::entry($id)) {
                $dropped = $id;
                break;
            }
        }
        $this->assertNotNull($dropped, 'fixture assumption: the registry holds a retired model the catalog dropped');
        $existing = $this->seedExistingFromCatalog([$target['id'] => $this->handAddedModel($target['id'])]);
        $existing[] = $this->beforeTheKey($this->stampFingerprint(array_merge($target, ['id' => $dropped])));
        $writes = [];
        $connection = $this->buildConnection(
            existing: $existing,
            expectedWrites: 2,
            onWrite: static function (array $params) use (&$writes): void {
                $writes[] = $params;
            },
        );

        $result = (new ModelSeeder($connection, 'prod', new LockFactory(new InMemoryStore())))->seed();

        $this->assertSame(1, $result->inserted);
        $this->assertNull($writes[0][0], 'added under a free id, not on the retired row');
    }

    /**
     * A catalog row as a release before BMODELS.BCATALOGKEY left it.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function beforeTheKey(array $row): array
    {
        $row['catalogKey'] = null;

        return $row;
    }

    /**
     * A catalog row an earlier release wrote under another id than the
     * catalog names, with the mark of its catalog entry and no key.
     *
     * @param array<string, mixed> $catalogRow
     *
     * @return array<string, mixed>
     */
    private function markedAs(int $id, array $catalogRow): array
    {
        $row = $this->beforeTheKey($this->stampFingerprint(array_merge($catalogRow, ['id' => $id])));
        $row['json'][ModelCatalog::ORIGIN_KEY] = (int) $catalogRow['id'];

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function handAddedModel(int $id): array
    {
        return [
            'id' => $id,
            'catalogKey' => null,
            'service' => 'Ollama',
            'name' => 'Hand-added model',
            'tag' => 'chat',
            'providerId' => 'hand-added:7b',
            'priceIn' => 0.0,
            'inUnit' => 'per1M',
            'priceOut' => 0.0,
            'outUnit' => 'per1M',
            'quality' => 5,
            'rating' => 0,
            'json' => ['description' => 'Added in Admin → Models'],
        ];
    }

    /**
     * The seeder reads the models and the open price intervals. No model here
     * has one; CatalogPriceIntervalsTest covers those that do.
     *
     * @param list<array<string, mixed>> $models
     *
     * @return \Closure(string): list<array<string, mixed>>
     */
    private static function rowsOrNoInterval(array $models): \Closure
    {
        return static fn (string $sql): array => str_contains($sql, 'BMODEL_PRICE_HISTORY') ? [] : $models;
    }

    /**
     * Build a Connection mock that returns the given rows for the seeder's
     * SELECT and asserts the expected number of write calls.
     *
     * @param list<array<string, mixed>>               $existing rows in catalog shape
     * @param (callable(array<int, mixed>): void)|null $onWrite
     */
    private function buildConnection(array $existing, int $expectedWrites, ?callable $onWrite = null): Connection
    {
        $mock = $this->createMock(Connection::class);

        $rows = array_map([$this, 'toDbRow'], $existing);

        // @phpstan-ignore-next-line method.notFound
        $mock->method('fetchAllAssociative')->willReturnCallback(self::rowsOrNoInterval($rows));

        // @phpstan-ignore-next-line method.notFound
        $expectation = $mock->expects($this->exactly($expectedWrites))->method('executeStatement');
        if (null === $onWrite) {
            $expectation->willReturn(1);
        } else {
            $expectation->willReturnCallback(function (string $sql, array $params = []) use ($onWrite): int {
                $onWrite($params);

                return 1;
            });
        }

        return $mock;
    }

    /**
     * @param list<array<string, mixed>> $catalog
     *
     * @return array<string, mixed>
     */
    private function pricedCatalogRow(array $catalog): array
    {
        foreach ($catalog as $row) {
            if ((float) ($row['priceIn'] ?? 0) > 0) {
                return $row;
            }
        }

        self::fail('Catalog has no positively priced row');
    }

    /**
     * Build a list of "existing" rows by overlaying the given catalog-shape
     * overrides on top of the full catalog. Indexes the override map by ID so
     * the calling test can target a specific catalog entry.
     *
     * @param array<int, array<string, mixed>> $overridesById
     *
     * @return list<array<string, mixed>>
     */
    private function seedExistingFromCatalog(array $overridesById): array
    {
        $rows = [];
        foreach (ModelCatalog::all() as $catalogRow) {
            $id = (int) $catalogRow['id'];
            if (isset($overridesById[$id])) {
                $rows[] = $overridesById[$id];
                continue;
            }
            $rows[] = $this->stampFingerprint($catalogRow);
        }

        return $rows;
    }

    /**
     * Translate a catalog-shape row into the BMODELS column shape returned by
     * Connection::fetchAllAssociative().
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toDbRow(array $row): array
    {
        return [
            'BID' => $row['id'],
            'BCATALOGKEY' => array_key_exists('catalogKey', $row) ? $row['catalogKey'] : ModelCatalog::key($row),
            'BSERVICE' => $row['service'],
            'BNAME' => $row['name'],
            'BTAG' => $row['tag'],
            'BPROVID' => $row['providerId'],
            'BPRICEIN' => $row['priceIn'],
            'BINUNIT' => $row['inUnit'],
            'BPRICEOUT' => $row['priceOut'],
            'BOUTUNIT' => $row['outUnit'],
            'BQUALITY' => $row['quality'],
            'BRATING' => $row['rating'],
            'BJSON' => json_encode($row['json'] ?? [], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * Embed the catalog fingerprint of $row into BJSON, mirroring what
     * ModelCatalog::upsert() persists at write time.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function stampFingerprint(array $row): array
    {
        $row['json'][ModelCatalog::FINGERPRINT_KEY] = ModelCatalog::fingerprint($row);

        return $row;
    }
}
