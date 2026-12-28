<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261209170000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the TrustedTokens euro-to-dollar correction against the test
 * database. Each case seeds the row the way it existed before the correction,
 * inside a rolled-back transaction, then applies the edit an operator might
 * have made.
 */
final class Version20261209170000Test extends KernelTestCase
{
    /** One euro in US dollars, the rate the catalog converts at. */
    private const USD_PER_EUR = 1.1165;

    /** BID => [old in, old out, old cached, euro in, euro out, euro cached] */
    private const RATES = [
        310 => [0.25, 1.50, 0.05, 0.25, 1.50, 0.05],
        311 => [0.25, 1.50, 0.05, 0.25, 1.50, 0.05],
        312 => [0.15, 0.60, 0.05, 0.15, 0.60, 0.05],
        331 => [1.50, 4.50, 0.30, 1.50, 4.50, 0.30],
        332 => [0.15, 0.30, 0.03, 0.30, 0.60, 0.06],
        333 => [0.15, 0.30, 0.03, 0.30, 0.60, 0.06],
        334 => [1.00, 3.00, 0.20, 1.00, 3.00, 0.20],
    ];

    /**
     * Description and context window the migration froze on 2026-12-09. The
     * catalog has since taken the windows TrustedTokens publishes and dropped
     * the word "experimental" for the two GLM-5.3 chat rows.
     *
     * BID => [description, context window]
     */
    private const FROZEN_CONTEXT = [
        331 => ['Z.ai GLM-5.3 via TrustedTokens (Germany) — experimental flagship for coding. Reasoning + tools. ~1M context.', '1048576'],
        332 => ['Z.ai GLM-5.3-Flash via TrustedTokens (Germany) — experimental fast multimodal model for agentic coding. Reasoning + tools + vision. ~1M context.', '1048576'],
        334 => ['TNG DeepSeek R1T2 Chimera via TrustedTokens (Germany) — production-stable merge of DeepSeek-R1, R1-0528 and V3-0324 for complex coding. Reasoning + tools. ~164K context.', '163840'],
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID IN (310, 311, 312, 331, 332, 333, 334)');
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function rows(): iterable
    {
        yield 'Qwen3.6 35B chat' => [310];
        yield 'Qwen3.6 35B vision' => [311];
        yield 'gpt-oss-120b' => [312];
        yield 'GLM-5.3' => [331];
        yield 'GLM-5.3-Flash chat' => [332];
        yield 'GLM-5.3-Flash vision' => [333];
        yield 'R1T2 Chimera' => [334];
    }

    /**
     * The catalog rate is the published euro rate times the conversion rate,
     * to four decimals. A row that kept the euro figure fails here.
     */
    #[DataProvider('rows')]
    public function testTheCatalogHoldsTheEuroRateInDollars(int $bid): void
    {
        [, , , $euroIn, $euroOut, $euroCached] = self::RATES[$bid];
        $row = $this->catalogRow($bid);

        self::assertEqualsWithDelta(round($euroIn * self::USD_PER_EUR, 4), (float) $row['priceIn'], 1e-9);
        self::assertEqualsWithDelta(round($euroOut * self::USD_PER_EUR, 4), (float) $row['priceOut'], 1e-9);
        self::assertEqualsWithDelta(round($euroCached * self::USD_PER_EUR, 4), (float) $row['json']['cache_read_price_per_1M'], 1e-9);
    }

    #[DataProvider('rows')]
    public function testItAuthorsTheRateWithTheFingerprintTheSeederExpects(int $bid): void
    {
        $this->givenPreviousRow($bid);

        $this->runMigration();

        $this->assertCorrected($bid);
        self::assertSame([], $this->openIntervals($bid));
    }

    public function testTheSeederLeavesACorrectedRowAsItIs(): void
    {
        $this->givenPreviousRow(333);
        $this->runMigration();
        $corrected = $this->fetchRow(333);

        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame($corrected, $this->fetchRow(333));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function rowsWithALaterContextWindow(): iterable
    {
        yield 'GLM-5.3' => [331];
        yield 'R1T2 Chimera' => [334];
    }

    /**
     * An install that runs this migration and the later catalog in one start:
     * the migration writes its snapshot, and the seed after it applies the
     * context window the catalog holds now.
     */
    #[DataProvider('rowsWithALaterContextWindow')]
    public function testTheSeederAppliesALaterContextWindowToACorrectedRow(int $bid): void
    {
        $this->givenPreviousRow($bid);
        $this->runMigration();
        self::assertSame(self::FROZEN_CONTEXT[$bid][1], $this->decodeJson($this->fetchRow($bid))['meta']['context_window']);

        self::getContainer()->get(ModelSeeder::class)->seed();

        $catalogRow = $this->catalogRow($bid);
        $json = $this->decodeJson($this->fetchRow($bid));
        self::assertSame(ModelCatalog::fingerprint($catalogRow), $json['__catalog_fingerprint'] ?? null);
        unset($json['__catalog_fingerprint']);
        self::assertSame($catalogRow['json'], $json);
        self::assertEqualsWithDelta((float) $catalogRow['priceIn'], (float) $this->fetchRow($bid)['BPRICEIN'], 1e-9);
    }

    public function testANonPriceAdminEditKeepsTheWholeRow(): void
    {
        $this->givenPreviousRow(331);
        $this->connection->executeStatement("UPDATE BMODELS SET BNAME = 'Our GLM' WHERE BID = 331");

        $this->runMigration();

        $row = $this->fetchRow(331);
        self::assertSame('Our GLM', $row['BNAME']);
        self::assertEqualsWithDelta(1.50, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta(0.30, (float) $this->decodeJson($row)['cache_read_price_per_1M'], 1e-9);
    }

    public function testAnOperatorInputPriceIsKept(): void
    {
        $this->givenPreviousRow(332);
        $this->connection->executeStatement('UPDATE BMODELS SET BPRICEIN = 0.5 WHERE BID = 332');

        $this->runMigration();

        $row = $this->fetchRow(332);
        self::assertEqualsWithDelta(0.5, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta(0.30, (float) $row['BPRICEOUT'], 1e-9);
    }

    public function testALegacyRowThatMatchesThePreviousSnapshotIsCorrected(): void
    {
        $this->givenPreviousRow(311);
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_REMOVE(BJSON, '$.__catalog_fingerprint') WHERE BID = 311");

        $this->runMigration();

        $this->assertCorrected(311);
    }

    public function testALegacyRowAnOperatorEditedIsKept(): void
    {
        $this->givenPreviousRow(311);
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BJSON = JSON_SET(JSON_REMOVE(BJSON, '$.__catalog_fingerprint'), '$.description', 'Our vision model') WHERE BID = 311",
        );

        $this->runMigration();

        $row = $this->fetchRow(311);
        self::assertEqualsWithDelta(0.25, (float) $row['BPRICEIN'], 1e-9);
        self::assertSame('Our vision model', $this->decodeJson($row)['description']);
    }

    public function testVisibilityFlagsSurviveTheCorrection(): void
    {
        $this->givenPreviousRow(312);
        $this->connection->executeStatement('UPDATE BMODELS SET BSELECTABLE = 0, BACTIVE = 0 WHERE BID = 312');

        $this->runMigration();

        $row = $this->fetchRow(312);
        self::assertSame(0, (int) $row['BSELECTABLE']);
        self::assertSame(0, (int) $row['BACTIVE']);
        self::assertEqualsWithDelta(0.1675, (float) $row['BPRICEIN'], 1e-9);
    }

    /**
     * An install that skipped releases still has the text of an older catalog
     * version, with the fingerprint of that seed. The seeder would apply the
     * catalog to it, so the migration does as well.
     */
    public function testARowSeededByAnOlderCatalogVersionIsCorrected(): void
    {
        $older = $this->previousRow(331);
        $older['json']['description'] = 'Description of an earlier catalog version';
        unset($older['json']['meta']['family']);
        ModelCatalog::upsert($this->connection, $older);

        $this->runMigration();

        $this->assertCorrected(331);
    }

    /**
     * A price set in the admin form: the price column, the `priceKnown` mark
     * the form adds to the row and an open admin interval. Neither the
     * migration nor the seed that follows it may take the price back.
     */
    public function testAPriceSetInTheAdminFormSurvivesTheMigrationAndTheSeed(): void
    {
        $this->givenPreviousRow(332);
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BPRICEIN = 0.5, BJSON = JSON_SET(BJSON, '$.meta.import', JSON_OBJECT('priceKnown', TRUE)) WHERE BID = 332",
        );
        $this->givenInterval(332, 'admin', 0.5, 0.30, 0.03, '2026-12-01 00:00:00');
        $edited = $this->fetchRow(332);

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame($edited, $this->fetchRow(332));
        $open = $this->openIntervals(332);
        self::assertCount(1, $open);
        self::assertSame('admin', $open[0]['BSOURCE']);
        self::assertEqualsWithDelta(0.5, (float) $open[0]['BPRICEIN'], 1e-9);
    }

    /**
     * LiteLLM does not list these models. Should a sync ever stamp one, the
     * seeder decides about it, not this migration.
     */
    public function testARowAPriceSyncStampedIsLeftToTheSeeder(): void
    {
        $previous = $this->previousRow(334);
        ModelCatalog::upsert($this->connection, CatalogPriceOwnership::stamp($previous, $previous));
        $before = $this->fetchRow(334);

        $this->runMigration();

        self::assertSame($before, $this->fetchRow(334));
    }

    public function testAnOpenAdminIntervalKeepsTheRowAndItsHistory(): void
    {
        $this->givenPreviousRow(332);
        $this->givenInterval(332, 'admin', 0.15, 0.30, 0.03, '2026-12-01 00:00:00');

        $this->runMigration();

        self::assertEqualsWithDelta(0.15, (float) $this->fetchRow(332)['BPRICEIN'], 1e-9);
        $open = $this->openIntervals(332);
        self::assertCount(1, $open);
        self::assertSame('admin', $open[0]['BSOURCE']);
    }

    /**
     * Billing reads an open interval before the row, so the row alone would
     * keep billing the euro figure.
     */
    public function testAnOpenIntervalAtThePreviousRateMovesWithTheRow(): void
    {
        $this->givenPreviousRow(332);
        $this->givenInterval(332, 'litellm', 0.15, 0.30, 0.03, '2026-10-01 00:00:00', '2026-12-01 00:00:00');
        $this->givenInterval(332, 'litellm', 0.15, 0.30, 0.03, '2026-12-01 00:00:00');

        $this->runMigration();

        $this->assertCorrected(332);
        $this->assertBillsTheCatalogRateFromHistory(332);
        $earlier = $this->connection->fetchAssociative(
            "SELECT BPRICEIN, BVALID_TO FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 332 AND BVALID_FROM = '2026-10-01 00:00:00'",
        );
        self::assertIsArray($earlier);
        self::assertEqualsWithDelta(0.15, (float) $earlier['BPRICEIN'], 1e-9);
        self::assertSame('2026-12-01 00:00:00', $earlier['BVALID_TO']);
    }

    /**
     * The row is the one the seeder wrote on the day of the migration. A row
     * a later catalog seeded before this migration ran is not recognised, and
     * its open interval stays. The container migrates before it seeds, and no
     * sync writes these rows, so that order needs a seed run by hand.
     */
    public function testARowTheSeederAlreadyCorrectedGetsItsHistoryMoved(): void
    {
        ModelCatalog::upsert($this->connection, $this->migrationEraCatalogRow(334));
        $this->givenInterval(334, 'litellm', 1.00, 3.00, 0.20, '2026-12-01 00:00:00');

        $this->runMigration();

        $this->assertBillsTheCatalogRateFromHistory(334);
    }

    /**
     * The admin form can change a column and leave BJSON as it was. Neither
     * the row nor its history may follow the correction then.
     *
     * @return iterable<string, array{string}>
     */
    public static function editsAfterTheRead(): iterable
    {
        yield 'provider id' => ["BPROVID = 'zai-org/GLM-5.3-Flash-custom'"];
        yield 'name' => ["BNAME = 'Our Flash'"];
        yield 'input price' => ['BPRICEIN = 0.5'];
        yield 'description' => ["BJSON = JSON_SET(BJSON, '$.description', 'edited after the read')"];
    }

    #[DataProvider('editsAfterTheRead')]
    public function testAChangeAfterTheReadIsNotOverwritten(string $edit): void
    {
        $this->givenPreviousRow(332);
        $this->givenInterval(332, 'litellm', 0.15, 0.30, 0.03, '2026-12-01 00:00:00');
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET '.$edit.' WHERE BID = 332');
        $edited = $this->fetchRow(332);

        $this->executeQueued($migration);

        self::assertSame($edited, $this->fetchRow(332));
        $open = $this->openIntervals(332);
        self::assertCount(1, $open);
        self::assertSame('litellm', $open[0]['BSOURCE']);
        self::assertEqualsWithDelta(0.15, (float) $open[0]['BPRICEIN'], 1e-9);
    }

    public function testItIsIdempotent(): void
    {
        $this->givenPreviousRow(332);
        $this->givenInterval(332, 'litellm', 0.15, 0.30, 0.03, '2026-12-01 00:00:00');

        $this->runMigration();
        $first = $this->fetchRow(332);
        $history = $this->connection->fetchAllAssociative('SELECT * FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 332 ORDER BY BID');
        $this->runMigration();

        self::assertSame($first, $this->fetchRow(332));
        self::assertSame($history, $this->connection->fetchAllAssociative('SELECT * FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 332 ORDER BY BID'));
    }

    private function givenPreviousRow(int $bid): void
    {
        ModelCatalog::upsert($this->connection, $this->previousRow($bid));
    }

    private function givenInterval(int $bid, string $source, float $in, float $out, ?float $cache, string $from, ?string $to = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."VALUES (:id, :in, 'per1M', :out, 'per1M', :cache, :source, :from, :to, :from)",
            ['id' => $bid, 'in' => $in, 'out' => $out, 'cache' => $cache, 'source' => $source, 'from' => $from, 'to' => $to],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openIntervals(int $bid): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT BSOURCE, BPRICEIN, BPRICEOUT, BCACHEPRICEIN FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id AND BVALID_TO IS NULL',
            ['id' => $bid],
        );
    }

    private function assertCorrected(int $bid): void
    {
        $catalogRow = $this->migrationEraCatalogRow($bid);
        $row = $this->fetchRow($bid);
        self::assertEqualsWithDelta((float) $catalogRow['priceIn'], (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta((float) $catalogRow['priceOut'], (float) $row['BPRICEOUT'], 1e-9);
        self::assertGreaterThan(self::RATES[$bid][0], (float) $row['BPRICEIN']);

        $json = $this->decodeJson($row);
        self::assertSame(ModelCatalog::fingerprint($catalogRow), $json['__catalog_fingerprint'] ?? null);
        unset($json['__catalog_fingerprint']);
        self::assertSame($catalogRow['json'], $json);
    }

    /**
     * One open interval at the catalog rate, and billing takes it from there.
     */
    private function assertBillsTheCatalogRateFromHistory(int $bid): void
    {
        $catalogRow = $this->catalogRow($bid);
        $open = $this->openIntervals($bid);
        self::assertCount(1, $open);
        self::assertSame('catalog', $open[0]['BSOURCE']);

        $snapshot = self::getContainer()->get(CostCalculationService::class)
            ->calculateCost(1_000_000, 1_000_000, 500_000, 0, $bid)->priceSnapshot;
        self::assertSame('history', $snapshot['source']);
        self::assertEqualsWithDelta((float) $catalogRow['priceIn'], (float) $snapshot['price_in'], 1e-9);
        self::assertEqualsWithDelta((float) $catalogRow['priceOut'], (float) $snapshot['price_out'], 1e-9);
        self::assertEqualsWithDelta((float) $catalogRow['json']['cache_read_price_per_1M'], (float) $snapshot['cache_price_in'], 1e-9);
    }

    /**
     * @return array<string, mixed>
     */
    private function previousRow(int $bid): array
    {
        [$in, $out, $cached] = self::RATES[$bid];
        $previous = $this->migrationEraCatalogRow($bid);
        $previous['priceIn'] = $in;
        $previous['priceOut'] = $out;
        $previous['json']['cache_read_price_per_1M'] = $cached;

        return $previous;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(int $bid): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT BNAME, BPROVID, BPRICEIN, BPRICEOUT, BSELECTABLE, BACTIVE, BJSON FROM BMODELS WHERE BID = :id',
            ['id' => $bid],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function decodeJson(array $row): array
    {
        $decoded = json_decode((string) $row['BJSON'], true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * The catalog row as the migration froze it. A later change to a field
     * that is not a price reaches the row through ModelSeeder, not here.
     *
     * @return array<string, mixed>
     */
    private function migrationEraCatalogRow(int $bid): array
    {
        $row = $this->catalogRow($bid);
        if (isset(self::FROZEN_CONTEXT[$bid])) {
            [$row['json']['description'], $row['json']['meta']['context_window']] = self::FROZEN_CONTEXT[$bid];
        }

        return $row;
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

    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261209170000.php';

        return new Version20261209170000($this->connection, new NullLogger());
    }
}
