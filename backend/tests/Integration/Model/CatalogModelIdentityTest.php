<?php

declare(strict_types=1);

namespace App\Tests\Integration\Model;

use App\Model\ModelCatalog;
use App\Repository\ModelRepository;
use App\Seed\ModelRetirementSeeder;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A catalog model is the same model on every install, whatever id it has
 * there: BMODELS.BCATALOGKEY holds its key. BMODELS also takes models made
 * at runtime, and one of them may hold the id the catalog names. These tests
 * put such a model on a catalog id in the real database and follow the
 * catalog model from the seeder to the key lookup.
 */
final class CatalogModelIdentityTest extends KernelTestCase
{
    private const KEY = 'groq:openai/gpt-oss-120b:chat';
    private const OTHER_KEY = 'groq:qwen/qwen3.6-27b:chat';

    private Connection $connection;
    private ModelRepository $models;

    /** @var array<string, mixed> */
    private array $catalogRow;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->models = self::getContainer()->get(ModelRepository::class);
        $this->catalogRow = ModelCatalog::find(self::KEY)[0];
    }

    public function testOnASeededInstallTheModelSitsAtTheCatalogsId(): void
    {
        $this->seed();

        self::assertSame($this->catalogRow['id'], ModelCatalog::localId($this->connection, $this->catalogRow));
        self::assertSame($this->catalogRow['id'], $this->models->findIdByCatalogKey(self::KEY));
    }

    public function testAModelThisInstallDoesNotHoldResolvesToNothing(): void
    {
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$this->catalogRow['id']]);

        self::assertNull($this->models->findIdByCatalogKey(self::KEY), 'the catalog\'s id is only where the next seed puts it');
    }

    public function testAKeyNeverResolvesToAnotherModelThatHoldsTheId(): void
    {
        $this->putAHandAddedModelOnTheCatalogsId();

        self::assertNull($this->models->findIdByCatalogKey(self::KEY), 'the id holds another model, and the catalog model is not seeded yet');
    }

    public function testTheSeederAddsTheModelUnderAFreeIdAndFindsItAgain(): void
    {
        $this->putAHandAddedModelOnTheCatalogsId();

        $first = $this->seed();
        $id = $this->models->findIdByCatalogKey(self::KEY);

        self::assertCount(1, $first->notes);
        self::assertNotNull($id);
        self::assertNotSame($this->catalogRow['id'], $id);
        self::assertSame(
            ['BPROVID' => $this->catalogRow['providerId'], 'BTAG' => 'chat', 'BCATALOGKEY' => self::KEY],
            $this->connection->fetchAssociative('SELECT BPROVID, BTAG, BCATALOGKEY FROM BMODELS WHERE BID = ?', [$id]),
        );
        self::assertNull($this->keyAt((int) $this->catalogRow['id']), 'the hand-added model has no key');
        self::assertSame('hand-added:7b', $this->providerIdAt((int) $this->catalogRow['id']), 'the hand-added model is not touched');

        $second = $this->seed();

        self::assertSame(0, $second->inserted, 'the model is found under its id, not added again');
        self::assertSame([], $second->notes);
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM BMODELS WHERE BPROVID = ? AND BTAG = ? AND LOWER(BSERVICE) = ?',
            [$this->catalogRow['providerId'], 'chat', 'groq'],
        ));
    }

    public function testARenamedModelUnderAnotherIdKeepsItsKey(): void
    {
        $this->putAHandAddedModelOnTheCatalogsId();
        $this->seed();
        $id = (int) $this->models->findIdByCatalogKey(self::KEY);
        $this->connection->executeStatement('UPDATE BMODELS SET BPROVID = ? WHERE BID = ?', ['renamed-by-admin', $id]);

        $result = $this->seed();

        self::assertSame(0, $result->inserted, 'the key says which catalog model the row is; no second copy');
        self::assertSame($id, $this->models->findIdByCatalogKey(self::KEY));
    }

    /**
     * The model sits on the id another catalog entry names: the next free id
     * an earlier run gave it is the number a later release uses. That entry
     * does not take the row over, and each key keeps its own model.
     */
    public function testAnotherCatalogEntryDoesNotTakeAModelThatSitsOnItsId(): void
    {
        $other = ModelCatalog::find(self::OTHER_KEY)[0];
        $this->putAHandAddedModelOnTheCatalogsId();
        $this->seed();
        $moved = (int) $this->models->findIdByCatalogKey(self::KEY);
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$other['id']]);
        $this->connection->executeStatement('UPDATE BMODELS SET BID = ? WHERE BID = ?', [$other['id'], $moved]);

        $this->seed();

        self::assertSame($other['id'], $this->models->findIdByCatalogKey(self::KEY));
        self::assertSame($this->catalogRow['providerId'], $this->providerIdAt((int) $other['id']), 'the row was not overwritten');
        $otherId = $this->models->findIdByCatalogKey(self::OTHER_KEY);
        self::assertNotNull($otherId);
        self::assertNotSame($other['id'], $otherId);
        self::assertSame($other['providerId'], $this->providerIdAt($otherId));
    }

    public function testARetirementReachesTheModelUnderAnotherId(): void
    {
        $retirements = ModelCatalog::retirements();
        // A retired model the catalog still lists: only such a row is seeded,
        // so only such a row can sit under another id.
        $entry = array_values(array_intersect(array_keys($retirements), array_column(ModelCatalog::all(), 'id')))[0] ?? null;
        self::assertNotNull($entry, 'the catalog lists at least one retired model');
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$entry]);
        $this->insertHandAddedModel($entry);
        $this->seed();
        $id = ModelCatalog::localId($this->connection, (array) ModelCatalog::entry($entry));
        self::assertNotNull($id);
        self::assertNotSame($entry, $id);
        $this->connection->executeStatement('UPDATE BMODELS SET BRETIREDON = NULL, BACTIVE = 1 WHERE BID = ?', [$id]);

        (new ModelRetirementSeeder($this->connection, new NullLogger()))->seed();

        self::assertSame(
            ['BRETIREDON' => $retirements[$entry]['retiredOn'], 'BACTIVE' => 0],
            array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, (array) $this->connection->fetchAssociative('SELECT BRETIREDON, BACTIVE FROM BMODELS WHERE BID = ?', [$id])),
        );
        self::assertSame(1, $this->activeAt($entry), 'the hand-added model on the retired entry\'s id is not retired');
    }

    /**
     * The successor of a retirement sits under another id here: the retired
     * row names the successor's id on this install, not the catalog's.
     */
    public function testARetirementNamesItsSuccessorUnderTheIdItHasHere(): void
    {
        [$entry, $successor] = $this->aRetiredCatalogModelWithASuccessor();
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$successor['id']]);
        $this->insertHandAddedModel((int) $successor['id']);
        $this->seed();
        $successorId = ModelCatalog::localId($this->connection, $successor);
        self::assertNotNull($successorId);
        self::assertNotSame($successor['id'], $successorId);
        $retiredId = (int) ModelCatalog::localId($this->connection, (array) ModelCatalog::entry($entry));
        $this->connection->executeStatement('UPDATE BMODELS SET BSUCCESSORID = NULL WHERE BID = ?', [$retiredId]);

        (new ModelRetirementSeeder($this->connection, new NullLogger()))->seed();

        self::assertSame($successorId, (int) $this->connection->fetchOne('SELECT BSUCCESSORID FROM BMODELS WHERE BID = ?', [$retiredId]));
    }

    /**
     * Rows written before BMODELS.BCATALOGKEY carry no key, and the model
     * may sit under another id, marked or not. The next seed gives each its
     * key where it is, and adds nothing.
     *
     * @return iterable<string, array{bool}>
     */
    public static function rowsFromBeforeTheKey(): iterable
    {
        yield 'marked with its catalog entry' => [true];
        yield 'added before marks existed' => [false];
    }

    #[DataProvider('rowsFromBeforeTheKey')]
    public function testARowFromBeforeTheKeyGetsItOnTheNextSeed(bool $marked): void
    {
        $this->putAHandAddedModelOnTheCatalogsId();
        $this->seed();
        $id = (int) $this->models->findIdByCatalogKey(self::KEY);
        self::assertSame($this->markAt($id), (string) $this->catalogRow['id'], 'a node of the release before finds the row by its mark');
        $this->connection->executeStatement(
            'UPDATE BMODELS SET BCATALOGKEY = NULL, BJSON = '.($marked ? 'JSON_SET(BJSON, ?, ?)' : 'JSON_REMOVE(BJSON, ?)').' WHERE BID = ?',
            $marked ? ['$.'.ModelCatalog::ORIGIN_KEY, $this->catalogRow['id'], $id] : ['$.'.ModelCatalog::ORIGIN_KEY, $id],
        );

        $result = $this->seed();

        self::assertSame(0, $result->inserted, 'no second copy');
        self::assertSame($id, $this->models->findIdByCatalogKey(self::KEY));
        self::assertSame($marked ? (string) $this->catalogRow['id'] : null, $this->markAt($id), 'the key leaves the mark as it was');
    }

    /**
     * A retired model the catalog dropped has no key to look for any more:
     * its row is the one at its old id that no live catalog entry claims,
     * without a key when it predates keys, or still carrying the key of the
     * dropped entry. A catalog model that later took that id is not it.
     */
    #[DataProvider('droppedRowKeys')]
    public function testARetiredModelTheCatalogDroppedIsTheRowAtItsIdNoLiveEntryClaims(?string $key): void
    {
        [$entry, $record] = $this->aRetiredModelTheCatalogDropped();
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$entry]);
        $this->insertOldModel($entry, $record['providerId'], '{}', null === $key ? null : sprintf($key, $record['providerId']));

        (new ModelRetirementSeeder($this->connection, new NullLogger()))->seed();

        self::assertSame(0, $this->activeAt($entry));

        $this->connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = NULL WHERE BCATALOGKEY = ?', [self::OTHER_KEY]);
        $this->connection->executeStatement('UPDATE BMODELS SET BACTIVE = 1, BRETIREDON = NULL, BCATALOGKEY = ? WHERE BID = ?', [self::OTHER_KEY, $entry]);

        (new ModelRetirementSeeder($this->connection, new NullLogger()))->seed();

        self::assertSame(1, $this->activeAt($entry), 'a row a live catalog entry claims is that model, not the dropped one');
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function droppedRowKeys(): iterable
    {
        yield 'written before keys' => [null];
        yield 'keeps the dropped key' => ['openai:%s:chat'];
    }

    /**
     * A release before keys moved a catalog model to another id when its
     * own was taken, and marked the row with its entry. When the catalog
     * later drops the entry, the retirement still reaches that row and
     * leaves the model holding the old id alone.
     */
    public function testARetiredModelTheCatalogDroppedIsFoundUnderTheIdItWasMovedTo(): void
    {
        [$entry, $record] = $this->aRetiredModelTheCatalogDropped();
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$entry]);
        $this->insertHandAddedModel($entry);
        $moved = 1 + (int) $this->connection->fetchOne('SELECT MAX(BID) FROM BMODELS');
        $this->insertOldModel($moved, $record['providerId'], (string) json_encode([ModelCatalog::ORIGIN_KEY => $entry]), null);

        (new ModelRetirementSeeder($this->connection, new NullLogger()))->seed();

        self::assertSame(0, $this->activeAt($moved));
        self::assertSame($record['retiredOn'], $this->connection->fetchOne('SELECT BRETIREDON FROM BMODELS WHERE BID = ?', [$moved]));
        self::assertSame(1, $this->activeAt($entry), 'the model that holds the old id is not the retired one');
    }

    public function testDisableAndEnableReachTheModelAndNotTheHolderOfItsId(): void
    {
        $this->putAHandAddedModelOnTheCatalogsId();
        $this->seed();
        $id = (int) $this->models->findIdByCatalogKey(self::KEY);

        ModelCatalog::disable($this->connection, $this->catalogRow);

        self::assertSame(0, $this->activeAt($id));
        self::assertSame(1, $this->activeAt((int) $this->catalogRow['id']), 'the hand-added model stays active');

        ModelCatalog::enable($this->connection, $this->catalogRow);

        self::assertSame((int) $this->catalogRow['active'], $this->activeAt($id));
    }

    public function testDisableAddsAMissingModelUnderAFreeIdWhenItsIdIsTaken(): void
    {
        $this->putAHandAddedModelOnTheCatalogsId();

        ModelCatalog::disable($this->connection, $this->catalogRow);
        $id = $this->models->findIdByCatalogKey(self::KEY);

        self::assertNotNull($id);
        self::assertNotSame($this->catalogRow['id'], $id);
        self::assertSame(0, $this->activeAt($id));
        self::assertSame(1, $this->activeAt((int) $this->catalogRow['id']));
    }

    public function testACatalogRowRenamedByAnAdministratorKeepsItsId(): void
    {
        $this->seed();
        $this->connection->executeStatement('UPDATE BMODELS SET BPROVID = ? WHERE BID = ?', ['renamed-by-admin', $this->catalogRow['id']]);

        $result = $this->seed();

        self::assertSame($this->catalogRow['id'], $this->models->findIdByCatalogKey(self::KEY), 'the seeder wrote this row once; an edit does not make it another model');
        self::assertSame(0, $result->inserted);
        self::assertSame('renamed-by-admin', $this->providerIdAt((int) $this->catalogRow['id']));
    }

    private function seed(): \App\Seed\SeedResult
    {
        $this->models->reset();

        return (new ModelSeeder($this->connection, 'prod', self::getContainer()->get('lock.factory')))->seed();
    }

    /**
     * What an administrator's "Add model" leaves behind: a row without a
     * catalog fingerprint. Here it has the id the catalog names for KEY.
     */
    private function putAHandAddedModelOnTheCatalogsId(): void
    {
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$this->catalogRow['id']]);
        $this->insertHandAddedModel((int) $this->catalogRow['id']);
    }

    private function insertHandAddedModel(int $id): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODELS (BID, BSERVICE, BNAME, BTAG, BSELECTABLE, BACTIVE, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BISDEFAULT, BSHOWWHENFREE, BJSON)'
            ." VALUES (?, 'Ollama', 'Hand-added model', 'chat', 1, 1, 'hand-added:7b', 0, 'per1M', 0, 'per1M', 5, 0, 0, 0, ?)",
            [$id, json_encode(['description' => 'Added in Admin → Models'], \JSON_THROW_ON_ERROR)],
        );
        $this->models->reset();
    }

    /**
     * @return array{int, array<string, mixed>} the retired entry and its successor's catalog row
     */
    private function aRetiredCatalogModelWithASuccessor(): array
    {
        foreach (ModelCatalog::retirements() as $entry => $record) {
            if (null !== $record['successor'] && null !== ModelCatalog::entry($entry)) {
                $successor = ModelCatalog::find($record['successor']);
                if (1 === count($successor)) {
                    return [$entry, $successor[0]];
                }
            }
        }

        self::fail('The catalog lists no retired model with a successor.');
    }

    private function keyAt(int $id): ?string
    {
        $key = $this->connection->fetchOne('SELECT BCATALOGKEY FROM BMODELS WHERE BID = ?', [$id]);

        return false === $key || null === $key ? null : (string) $key;
    }

    private function providerIdAt(int $id): string
    {
        return (string) $this->connection->fetchOne('SELECT BPROVID FROM BMODELS WHERE BID = ?', [$id]);
    }

    /**
     * @return array{int, array{providerId: string, retiredOn: string, successor: string|null, reason: string, key?: string}}
     */
    private function aRetiredModelTheCatalogDropped(): array
    {
        foreach (ModelCatalog::retirements() as $id => $record) {
            if (null === ModelCatalog::entry($id)) {
                return [$id, $record];
            }
        }
        self::fail('the registry holds a retired model the catalog dropped');
    }

    private function insertOldModel(int $id, string $providerId, string $json, ?string $key): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODELS (BID, BSERVICE, BNAME, BTAG, BSELECTABLE, BACTIVE, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BISDEFAULT, BSHOWWHENFREE, BJSON, BCATALOGKEY)'
            ." VALUES (?, 'OpenAI', 'Old model', 'chat', 1, 1, ?, 0, 'per1M', 0, 'per1M', 5, 0, 0, 0, ?, ?)",
            [$id, $providerId, $json, $key],
        );
    }

    private function markAt(int $id): ?string
    {
        $mark = $this->connection->fetchOne('SELECT JSON_VALUE(BJSON, ?) FROM BMODELS WHERE BID = ?', ['$.'.ModelCatalog::ORIGIN_KEY, $id]);

        return false === $mark || null === $mark ? null : (string) $mark;
    }

    private function activeAt(int $id): int
    {
        return (int) $this->connection->fetchOne('SELECT BACTIVE FROM BMODELS WHERE BID = ?', [$id]);
    }
}
