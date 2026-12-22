<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Entity\Model;
use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261222160000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the Gemini 4 Carbon price move against the test database. Each case
 * stores the introductory price the way an install may still hold it, inside a
 * rolled-back transaction.
 */
final class Version20261222160000Test extends KernelTestCase
{
    private const CHAT_BID = 433;
    private const VISION_BID = 434;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID IN (433, 434)');
        $this->givenIntroRow(self::CHAT_BID);
        $this->givenIntroRow(self::VISION_BID);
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
            $this->assertRowPrice($bid, 4.0, 20.0, 0.20);
            self::assertSame('Text of an earlier release', $this->json($bid)['description']);
        }

        self::getContainer()->get(ModelSeeder::class)->seed();

        foreach ([self::CHAT_BID, self::VISION_BID] as $bid) {
            $catalogRow = $this->catalogRow($bid);
            $json = $this->json($bid);
            self::assertSame(ModelCatalog::fingerprint($catalogRow), $json['__catalog_fingerprint'] ?? null);
            self::assertSame($catalogRow['json']['description'], $json['description']);
        }
    }

    /**
     * The seeder leaves a row an administrator renamed as it is, price
     * included, so without the migration it would bill half of Google's price.
     */
    public function testARowAnAdministratorRenamedIsBilledAtTheRegularPrice(): void
    {
        $this->connection->executeStatement("UPDATE BMODELS SET BNAME = 'Our Carbon' WHERE BID = 433");
        $fingerprint = $this->json(self::CHAT_BID)['__catalog_fingerprint'];

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        $this->assertRowPrice(self::CHAT_BID, 4.0, 20.0, 0.20);
        self::assertSame('Our Carbon', $this->connection->fetchOne('SELECT BNAME FROM BMODELS WHERE BID = 433'));
        self::assertSame($fingerprint, $this->json(self::CHAT_BID)['__catalog_fingerprint']);
        $this->assertBills(self::CHAT_BID, 'model');
    }

    /**
     * @return iterable<string, array{string, float, float, float}>
     */
    public static function operatorPrices(): iterable
    {
        yield 'input price' => ['BPRICEIN = 3', 3.0, 10.0, 0.10];
        yield 'output price' => ['BPRICEOUT = 12', 2.0, 12.0, 0.10];
        yield 'unit' => ["BINUNIT = 'per1K'", 2.0, 10.0, 0.10];
        yield 'another provider' => ["BSERVICE = 'OpenRouter'", 2.0, 10.0, 0.10];
    }

    #[DataProvider('operatorPrices')]
    public function testAPriceThatIsNotTheIntroPriceIsKept(string $edit, float $in, float $out, float $cache): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET '.$edit.' WHERE BID = 433');

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, $in, $out, $cache);
    }

    public function testAnOperatorCacheRateIsKept(): void
    {
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.cache_read_price_per_1M', 0.5) WHERE BID = 433");

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, 4.0, 20.0, 0.5);
    }

    /**
     * A sync stamped the row while the intro price was in force. The stamp
     * names the catalog price of that day, so the seeder applies the new one.
     */
    public function testARowAPriceSyncStampedEndsAtTheCatalogPrice(): void
    {
        $intro = $this->introRow(self::CHAT_BID);
        ModelCatalog::upsert($this->connection, CatalogPriceOwnership::stamp($intro, $intro));

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        $this->assertRowPrice(self::CHAT_BID, 4.0, 20.0, 0.20);
        self::assertSame(ModelCatalog::fingerprint($this->catalogRow(self::CHAT_BID)), $this->json(self::CHAT_BID)['__catalog_fingerprint']);
    }

    /**
     * @return iterable<string, array{string, ?float, ?float}>
     */
    public static function openIntervals(): iterable
    {
        yield 'price sync' => ['litellm', 0.10, 0.20];
        yield 'administrator, no cache rate' => ['admin', null, null];
        yield 'own cache rate' => ['admin', 0.5, 0.5];
    }

    /**
     * Billing reads an open interval before the row, also when the seeder
     * already moved the row.
     */
    #[DataProvider('openIntervals')]
    public function testAnOpenIntervalAtTheIntroPriceMoves(string $source, ?float $cache, ?float $expectedCache): void
    {
        ModelCatalog::upsert($this->connection, $this->catalogRow(self::CHAT_BID));
        $this->givenInterval($source, 2.0, 10.0, $cache);

        $this->runMigration();

        $open = $this->intervals('BVALID_TO IS NULL');
        self::assertCount(1, $open);
        self::assertSame($source, $open[0]['BSOURCE']);
        self::assertEqualsWithDelta(4.0, (float) $open[0]['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta(20.0, (float) $open[0]['BPRICEOUT'], 1e-9);
        self::assertSame($expectedCache, null === $open[0]['BCACHEPRICEIN'] ? null : (float) $open[0]['BCACHEPRICEIN']);
        $closed = $this->intervals('BVALID_TO IS NOT NULL');
        self::assertCount(1, $closed);
        self::assertEqualsWithDelta(2.0, (float) $closed[0]['BPRICEIN'], 1e-9);
        $this->assertBills(self::CHAT_BID, 'history');
    }

    public function testAnOpenIntervalAtAnotherPriceIsKept(): void
    {
        $this->givenInterval('admin', 3.0, 10.0, 0.10);
        $before = $this->intervals('1 = 1');

        $this->runMigration();

        self::assertSame($before, $this->intervals('1 = 1'));
    }

    /**
     * Billing reads the newest open interval. Reopening an older one from now
     * would put it before the operator's price.
     */
    public function testAnOlderIntervalLeftOpenDoesNotReplaceANewerPrice(): void
    {
        $this->givenInterval('admin', 2.0, 10.0, 0.10);
        $this->givenInterval('admin', 3.0, 12.0, 0.10, '2026-11-20 00:00:00');
        $before = $this->intervals('1 = 1');

        $this->runMigration();

        self::assertSame($before, $this->intervals('1 = 1'));
    }

    public function testAnEditAfterTheReadIsNotOverwritten(): void
    {
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET BPRICEIN = 3 WHERE BID = 433');

        $this->executeQueued($migration);

        $this->assertRowPrice(self::CHAT_BID, 3.0, 10.0, 0.10);
    }

    public function testItIsIdempotent(): void
    {
        $this->givenInterval('litellm', 2.0, 10.0, 0.10);

        $this->runMigration();
        $row = $this->json(self::CHAT_BID);
        $history = $this->intervals('1 = 1');
        $this->runMigration();

        self::assertSame($row, $this->json(self::CHAT_BID));
        self::assertSame($history, $this->intervals('1 = 1'));
    }

    private function givenIntroRow(int $bid): void
    {
        ModelCatalog::upsert($this->connection, $this->introRow($bid));
    }

    /**
     * @return array<string, mixed>
     */
    private function introRow(int $bid): array
    {
        $row = $this->catalogRow($bid);
        $row['priceIn'] = 2.0;
        $row['priceOut'] = 10.0;
        $row['json']['description'] = 'Text of an earlier release';
        $row['json']['cache_read_price_per_1M'] = 0.10;

        return $row;
    }

    private function givenInterval(string $source, float $in, float $out, ?float $cache, string $from = '2026-11-15 00:00:00'): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."VALUES (433, :in, 'per1M', :out, 'per1M', :cache, :source, :from, NULL, :from)",
            ['in' => $in, 'out' => $out, 'cache' => $cache, 'source' => $source, 'from' => $from],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function intervals(string $where): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 433 AND '.$where.' ORDER BY BID');
    }

    private function assertRowPrice(int $bid, float $in, float $out, float $cache): void
    {
        $row = $this->connection->fetchAssociative('SELECT BPRICEIN, BPRICEOUT FROM BMODELS WHERE BID = :id', ['id' => $bid]);
        self::assertIsArray($row);
        self::assertEqualsWithDelta($in, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta($out, (float) $row['BPRICEOUT'], 1e-9);
        self::assertEqualsWithDelta($cache, (float) $this->json($bid)['cache_read_price_per_1M'], 1e-9);
    }

    private function assertBills(int $bid, string $source): void
    {
        self::getContainer()->get('doctrine')->getManagerForClass(Model::class)?->clear();
        $result = self::getContainer()->get(CostCalculationService::class)->calculateCost(1_000_000, 1_000_000, 0, 0, $bid);

        self::assertSame($source, $result->priceSnapshot['source']);
        self::assertSame('24.000000', $result->totalCost);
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
        require_once dirname(__DIR__, 2).'/migrations/Version20261222160000.php';

        return new Version20261222160000($this->connection, new NullLogger());
    }
}
