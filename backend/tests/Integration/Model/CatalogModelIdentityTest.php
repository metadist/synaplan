<?php

declare(strict_types=1);

namespace App\Tests\Integration\Model;

use App\Model\ModelCatalog;
use App\Repository\ModelRepository;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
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

        return (new ModelSeeder($this->connection, 'prod'))->seed();
    }

    /**
     * What an administrator's "Add model" leaves behind: a row without a
     * catalog fingerprint. Here it has the id the catalog names for KEY.
     */
    private function putAHandAddedModelOnTheCatalogsId(): void
    {
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = ?', [$this->catalogRow['id']]);
        $this->connection->executeStatement(
            'INSERT INTO BMODELS (BID, BSERVICE, BNAME, BTAG, BSELECTABLE, BACTIVE, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BISDEFAULT, BSHOWWHENFREE, BJSON)'
            ." VALUES (?, 'Ollama', 'Hand-added model', 'chat', 1, 1, 'hand-added:7b', 0, 'per1M', 0, 'per1M', 5, 0, 0, 0, ?)",
            [$this->catalogRow['id'], json_encode(['description' => 'Added in Admin → Models'], \JSON_THROW_ON_ERROR)],
        );
        $this->models->reset();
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
