<?php

declare(strict_types=1);

namespace App\Tests\Integration\Model;

use App\Model\ModelCatalog;
use App\Repository\ModelRepository;
use App\Seed\ModelRetirementSeeder;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A catalog model is the same model on every install, whatever id it has
 * there. BMODELS also takes models made at runtime, and one of them may
 * hold the id the catalog names. These tests put such a model on a catalog
 * id in the real database and follow the catalog model from the seeder to
 * the key lookup.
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

    public function testAnUnseededModelIsExpectedAtTheCatalogsIdWhileThatIsFree(): void
    {
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$this->catalogRow['id']]);

        self::assertSame($this->catalogRow['id'], $this->models->findIdByCatalogKey(self::KEY));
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
            ['BPROVID' => $this->catalogRow['providerId'], 'BTAG' => 'chat'],
            $this->connection->fetchAssociative('SELECT BPROVID, BTAG FROM BMODELS WHERE BID = ?', [$id]),
        );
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

        self::assertSame(0, $result->inserted, 'the mark says which catalog entry the row is; no second copy');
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
        $id = ModelCatalog::localIdOfEntry($this->connection, $entry);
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

    public function testARetirementNamesItsSuccessorUnderTheIdItHasHere(): void
    {
        [$retired, $successorKey] = $this->retirementWithAListedSuccessor();
        $successorEntry = (int) ModelCatalog::successorBid($retired);
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$successorEntry]);
        $this->insertHandAddedModel($successorEntry);
        $this->seed();
        $successorId = $this->models->findIdByCatalogKey($successorKey);
        self::assertNotNull($successorId);
        self::assertNotSame($successorEntry, $successorId);

        (new ModelRetirementSeeder($this->connection, new NullLogger()))->seed();

        $retiredId = ModelCatalog::localIdOfEntry($this->connection, $retired);
        self::assertNotNull($retiredId);
        self::assertSame(
            $successorId,
            (int) $this->connection->fetchOne('SELECT BSUCCESSORID FROM BMODELS WHERE BID = ?', [$retiredId]),
            'the successor is the catalog model, not the hand-added model on its id',
        );
    }

    /**
     * The state the first release left: the model under another id, with a
     * fingerprint and no mark.
     */
    public function testAModelAddedBeforeMarksExistedKeepsItsKeyAndIsMarkedByTheNextSeed(): void
    {
        $this->putAHandAddedModelOnTheCatalogsId();
        $this->seed();
        $id = (int) $this->models->findIdByCatalogKey(self::KEY);
        $this->connection->executeStatement('UPDATE BMODELS SET BJSON = JSON_REMOVE(BJSON, ?) WHERE BID = ?', ['$.'.ModelCatalog::ORIGIN_KEY, $id]);
        $this->models->reset();

        self::assertSame($id, $this->models->findIdByCatalogKey(self::KEY), 'the key resolves before the next seed');

        $result = $this->seed();

        self::assertSame(0, $result->inserted, 'no second copy');
        self::assertSame($id, $this->models->findIdByCatalogKey(self::KEY));
        self::assertSame(
            (string) $this->catalogRow['id'],
            (string) $this->connection->fetchOne('SELECT JSON_VALUE(BJSON, ?) FROM BMODELS WHERE BID = ?', ['$.'.ModelCatalog::ORIGIN_KEY, $id]),
        );
    }

    public function testAnEntryTheCatalogNoLongerListsIsFoundByItsMark(): void
    {
        $this->putAHandAddedModelOnTheCatalogsId();
        $this->seed();
        $id = (int) $this->models->findIdByCatalogKey(self::KEY);
        $gone = 987654;
        $this->connection->executeStatement('UPDATE BMODELS SET BJSON = JSON_SET(BJSON, ?, ?) WHERE BID = ?', ['$.'.ModelCatalog::ORIGIN_KEY, $gone, $id]);

        self::assertSame($id, ModelCatalog::localIdOfEntry($this->connection, $gone));
        self::assertSame(987655, ModelCatalog::localIdOfEntry($this->connection, 987655), 'no mark: the row with that id, as before');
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
     * A retired model the catalog still lists, with a successor key that
     * names one listed model: both have a row on a seeded install.
     *
     * @return array{int, string} the retired entry and its successor's key
     */
    private function retirementWithAListedSuccessor(): array
    {
        $listed = array_column(ModelCatalog::all(), 'id');
        foreach (ModelCatalog::retirements() as $entry => $retirement) {
            $successor = ModelCatalog::successorBid($entry);
            if (null !== $retirement['successor'] && null !== $successor && $successor !== $entry && \in_array($entry, $listed, true)) {
                return [$entry, $retirement['successor']];
            }
        }

        self::fail('The catalog lists no retired model with a successor it lists too.');
    }

    private function providerIdAt(int $id): string
    {
        return (string) $this->connection->fetchOne('SELECT BPROVID FROM BMODELS WHERE BID = ?', [$id]);
    }

    private function activeAt(int $id): int
    {
        return (int) $this->connection->fetchOne('SELECT BACTIVE FROM BMODELS WHERE BID = ?', [$id]);
    }
}
