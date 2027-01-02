<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20270102110000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the Kimi K3.1 Pro price move against the test database. Each case
 * stores the previous price the way an install may still hold it, inside a
 * rolled-back transaction.
 */
final class Version20270102110000Test extends KernelTestCase
{
    private const CHAT_BID = 402;
    private const VISION_BID = 403;

    /** An id no catalog row names, for the installation that holds the row elsewhere. */
    private const OTHER_BID = 990402;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID IN (402, 403)');
        $this->givenPreviousRow(self::CHAT_BID);
        $this->givenPreviousRow(self::VISION_BID);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAManagedRowMovesAndTheSeederStillManagesIt(): void
    {
        $this->runMigration();

        foreach ([self::CHAT_BID, self::VISION_BID] as $bid) {
            $this->assertRowPrice($bid, 1.0, 5.0, 0.10);
            self::assertSame('Text of an earlier release', $this->json($bid)['description']);
        }

        self::getContainer()->get(ModelSeeder::class)->seed();

        foreach ([self::CHAT_BID, self::VISION_BID] as $bid) {
            $catalogRow = $this->catalogRow($bid);
            $json = $this->json($bid);
            self::assertSame(ModelCatalog::fingerprint($catalogRow), $json['__catalog_fingerprint'] ?? null);
            self::assertSame($catalogRow['json']['description'], $json['description']);
            $this->assertRowPrice($bid, 1.0, 5.0, 0.10);
        }
        $this->assertBills(self::CHAT_BID, 'model', '6.000000');
    }

    /**
     * The seeder leaves a row an administrator renamed as it is, price
     * included, so without the migration it would keep twice the provider's
     * price.
     */
    public function testARowAnAdministratorRenamedMovesAndKeepsItsName(): void
    {
        $this->connection->executeStatement("UPDATE BMODELS SET BNAME = 'Our Kimi' WHERE BID = 402");
        $fingerprint = $this->json(self::CHAT_BID)['__catalog_fingerprint'];

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
        self::assertSame('Our Kimi', $this->connection->fetchOne('SELECT BNAME FROM BMODELS WHERE BID = 402'));
        self::assertSame($fingerprint, $this->json(self::CHAT_BID)['__catalog_fingerprint']);
        $this->assertBills(self::CHAT_BID, 'model', '6.000000');
    }

    /**
     * The two earlier Kimi price migrations named BIDs. An installation that
     * holds the row under another id was not reached by them.
     */
    public function testARowUnderAnotherIdMoves(): void
    {
        $this->connection->executeStatement('DELETE FROM BUSELOG WHERE BMODEL_ID = 402');
        $this->connection->executeStatement('UPDATE BMODELS SET BID = :other WHERE BID = 402', ['other' => self::OTHER_BID]);

        $this->runMigration();

        $this->assertRowPrice(self::OTHER_BID, 1.0, 5.0, 0.10);
    }

    /**
     * @return iterable<string, array{string, float, float}>
     */
    public static function operatorPrices(): iterable
    {
        yield 'input price' => ['BPRICEIN = 3', 3.0, 10.0];
        yield 'output price' => ['BPRICEOUT = 12', 2.0, 12.0];
        yield 'unit' => ["BINUNIT = 'per1K'", 2.0, 10.0];
        yield 'another provider' => ["BSERVICE = 'OpenRouter'", 2.0, 10.0];
        yield 'another partner' => ["BPROVID = 'moonshotai/Kimi-K3.1-Pro:baseten'", 2.0, 10.0];
    }

    #[DataProvider('operatorPrices')]
    public function testAPriceThatIsNotThePreviousPriceIsKept(string $edit, float $in, float $out): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET '.$edit.' WHERE BID = 402');

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, $in, $out, 0.20);
    }

    public function testAnOperatorCacheRateIsKept(): void
    {
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.cache_read_price_per_1M', 0.5) WHERE BID = 402");

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.5);
    }

    /**
     * An administrator who set a price has an open interval of their own.
     * Billing reads it before the row, and it stays theirs.
     */
    public function testAnAdministratorsPriceGoesOnBeingBilled(): void
    {
        $this->givenInterval('admin', 2.0, 10.0, 0.20);
        $before = $this->intervals();

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame($before, $this->intervals());
        $this->assertBills(self::CHAT_BID, 'history', '12.000000');
    }

    /**
     * No price sync writes these rows. Should an interval of one exist all the
     * same, the seeder closes it once the row says another price.
     */
    public function testAnIntervalThatIsNotAnAdministratorsEndsWithTheSeed(): void
    {
        $this->givenInterval('litellm', 2.0, 10.0, 0.20);

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        foreach ($this->intervals() as $interval) {
            self::assertNotNull($interval['BVALID_TO']);
        }
        $this->assertBills(self::CHAT_BID, 'model', '6.000000');
    }

    public function testAnEditAfterTheReadIsNotOverwritten(): void
    {
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET BPRICEIN = 3 WHERE BID = 402');

        $this->executeQueued($migration);

        $this->assertRowPrice(self::CHAT_BID, 3.0, 10.0, 0.20);
    }

    public function testItIsIdempotent(): void
    {
        $this->runMigration();
        $first = $this->connection->fetchAllAssociative('SELECT BID, BPRICEIN, BPRICEOUT, BJSON FROM BMODELS WHERE BID IN (402, 403) ORDER BY BID');
        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
        $this->executeQueued($migration);
        self::assertSame($first, $this->connection->fetchAllAssociative('SELECT BID, BPRICEIN, BPRICEOUT, BJSON FROM BMODELS WHERE BID IN (402, 403) ORDER BY BID'));
    }

    private function givenPreviousRow(int $bid): void
    {
        $row = $this->catalogRow($bid);
        $row['priceIn'] = 2.0;
        $row['priceOut'] = 10.0;
        $row['json']['description'] = 'Text of an earlier release';
        $row['json']['cache_read_price_per_1M'] = 0.20;

        ModelCatalog::upsert($this->connection, $row);
    }

    private function givenInterval(string $source, float $in, float $out, ?float $cache): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."VALUES (402, :in, 'per1M', :out, 'per1M', :cache, :source, '2026-11-15 00:00:00', NULL, '2026-11-15 00:00:00')",
            ['in' => $in, 'out' => $out, 'cache' => $cache, 'source' => $source],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function intervals(): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 402 ORDER BY BID');
    }

    private function assertRowPrice(int $bid, float $in, float $out, float $cache): void
    {
        $row = $this->connection->fetchAssociative('SELECT BPRICEIN, BPRICEOUT FROM BMODELS WHERE BID = :id', ['id' => $bid]);
        self::assertIsArray($row);
        self::assertEqualsWithDelta($in, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta($out, (float) $row['BPRICEOUT'], 1e-9);
        self::assertEqualsWithDelta($cache, (float) $this->json($bid)['cache_read_price_per_1M'], 1e-9);
    }

    /**
     * One million input and one million output tokens, so the total is the
     * two prices added up.
     */
    private function assertBills(int $bid, string $source, string $total): void
    {
        self::getContainer()->get('doctrine')->getManagerForClass(Model::class)?->clear();
        $result = self::getContainer()->get(CostCalculationService::class)->calculateCost(1_000_000, 1_000_000, 0, 0, $bid);

        self::assertSame($source, $result->priceSnapshot['source']);
        self::assertSame($total, $result->totalCost);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(int $bid): array
    {
        $decoded = json_decode((string) $this->connection->fetchOne('SELECT BJSON FROM BMODELS WHERE BID = :id', ['id' => $bid]), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function catalogRow(int $bid): array
    {
        foreach (ModelCatalog::all() as $row) {
            if ($bid === $row['id']) {
                return $row;
            }
        }
        self::fail('BID '.$bid.' is not in ModelCatalog');
    }

    private function runMigration(): void
    {
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->executeQueued($migration);
    }

    private function executeQueued(AbstractMigration $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement(
                $query->getStatement(),
                $query->getParameters(),
                $query->getTypes()
            );
        }
    }

    /**
     * migrations/ is outside the composer autoload map — Doctrine discovers
     * these files by path at runtime, so the test has to load it itself.
     */
    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20270102110000.php';

        return new Version20270102110000($this->connection, new NullLogger());
    }
}
